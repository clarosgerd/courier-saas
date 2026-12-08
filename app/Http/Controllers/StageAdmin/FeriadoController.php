<?php

namespace App\Http\Controllers\StageAdmin;

use App\Http\Controllers\Controller;
use App\Models\Ciudad;
use App\Models\Feriado;
use App\Support\Calendario\FeriadosBolivia;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * StageADMIN · Feriados: nacionales o de un departamento. Los días que no son hábiles (domingos y
 * feriados) se saltan en la fecha estimada de entrega, en las fechas que puede elegir el
 * destinatario y en la generación de recojos programados.
 *
 * `importar` carga los feriados de Bolivia de un año (nacionales, con Carnaval, Viernes Santo y
 * Corpus Christi calculados, y los aniversarios departamentales); los que ya estaban no se tocan.
 */
#[Group('Feriados', weight: 3)]
class FeriadoController extends Controller
{
    /** Los feriados de un año (por defecto, el actual), por fecha. */
    public function index(Request $request): JsonResponse
    {
        $d = $request->validate([
            'anio' => ['sometimes', 'integer', 'between:2000,2100'],
            /** Solo los nacionales y los de ese departamento. */
            'departamento' => ['sometimes', 'string', 'max:60'],
        ]);
        $anio = (int) ($d['anio'] ?? now()->year);

        $feriados = Feriado::whereYear('fecha', $anio)
            ->when($d['departamento'] ?? null, fn ($q, $dep) => $q->where(fn ($w) => $w->whereNull('departamento')->orWhere('departamento', $dep)))
            ->orderBy('fecha')->orderBy('departamento')->get();

        return response()->json(['data' => $feriados->map(fn (Feriado $f) => $this->json($f)), 'departamentos' => $this->departamentos()]);
    }

    #[BodyParameter('fecha', type: 'string', description: 'YYYY-MM-DD.', required: true, example: '2026-12-24')]
    #[BodyParameter('nombre', type: 'string', required: true, example: 'Nochebuena')]
    #[BodyParameter('departamento', type: 'string|null', description: 'null: nacional. Si no, un departamento de las ciudades (ej. "Santa Cruz").')]
    public function store(Request $request): JsonResponse
    {
        $d = $this->validar($request);
        $this->exigirLibre($d['fecha'], $d['departamento'] ?? null);

        return response()->json(['data' => $this->json(Feriado::create($d))], 201);
    }

    #[BodyParameter('fecha', type: 'string', description: 'YYYY-MM-DD.', example: '2026-12-24')]
    #[BodyParameter('nombre', type: 'string', example: 'Nochebuena')]
    #[BodyParameter('departamento', type: 'string|null', description: 'null: nacional.')]
    public function update(Request $request, int $feriado): JsonResponse
    {
        $f = Feriado::findOrFail($feriado);
        $d = $this->validar($request, true);
        $this->exigirLibre($d['fecha'] ?? $f->fecha->toDateString(), array_key_exists('departamento', $d) ? $d['departamento'] : $f->departamento, $f->id);
        $f->update($d);

        return response()->json(['data' => $this->json($f->fresh())]);
    }

    public function destroy(int $feriado): JsonResponse
    {
        Feriado::findOrFail($feriado)->delete();

        return response()->json(['message' => 'Feriado eliminado.']);
    }

    /** Importar los feriados de Bolivia de un año. Responde cuántos agregó y cuántos ya estaban. */
    public function importar(Request $request): JsonResponse
    {
        $anio = (int) $request->validate(['anio' => ['required', 'integer', 'between:2000,2100']])['anio'];
        $agregados = 0;
        $lista = FeriadosBolivia::delAnio($anio);
        foreach ($lista as $f) {
            $existe = Feriado::whereDate('fecha', $f['fecha'])
                ->when($f['departamento'], fn ($q, $dep) => $q->where('departamento', $dep), fn ($q) => $q->whereNull('departamento'))->exists();
            if (! $existe) {
                Feriado::create([...$f, 'importado' => true]);
                $agregados++;
            }
        }

        return response()->json(['data' => ['anio' => $anio, 'agregados' => $agregados, 'ya_estaban' => count($lista) - $agregados]], 201);
    }

    private function validar(Request $request, bool $parcial = false): array
    {
        $req = $parcial ? 'sometimes' : 'required';

        return $request->validate([
            'fecha' => [$req, 'date_format:Y-m-d'],
            'nombre' => [$req, 'string', 'max:80'],
            /** Vacío o null: nacional. Si no, un departamento de las ciudades (ej. "Santa Cruz"). */
            'departamento' => ['sometimes', 'nullable', 'string', Rule::in($this->departamentos())],
        ], [], ['departamento' => 'departamento']);
    }

    private function exigirLibre(string $fecha, ?string $departamento, ?int $menos = null): void
    {
        $existe = Feriado::whereDate('fecha', $fecha)->when($menos, fn ($q) => $q->whereKeyNot($menos))
            ->when($departamento, fn ($q, $dep) => $q->where('departamento', $dep), fn ($q) => $q->whereNull('departamento'))->exists();
        if ($existe) {
            throw ValidationException::withMessages(['fecha' => 'Ya hay un feriado '.($departamento ? "de {$departamento}" : 'nacional').' ese día.']);
        }
    }

    /** @return list<string> */
    private function departamentos(): array
    {
        return Ciudad::whereNotNull('departamento')->distinct()->orderBy('departamento')->pluck('departamento')->all();
    }

    private function json(Feriado $f): array
    {
        return [
            'id' => $f->id, 'fecha' => $f->fecha->toDateString(), 'nombre' => $f->nombre,
            /** null = nacional. */
            'departamento' => $f->departamento,
            /** Vino de "Importar feriados del año" (la empresa puede corregirlo). */
            'importado' => $f->importado,
        ];
    }
}
