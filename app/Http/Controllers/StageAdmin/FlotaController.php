<?php

namespace App\Http\Controllers\StageAdmin;

use App\Http\Controllers\Controller;
use App\Models\DocumentoVehiculo;
use App\Models\InspeccionVehiculo;
use App\Models\MantenimientoVehiculo;
use App\Models\Vehiculo;
use App\Support\Calendario\Calendario;
use App\Support\Flota\EstadoFlota;
use App\Support\ParametrosEmpresa;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * StageADMIN · ADM-06 Flota F2: inspecciones diarias (las carga el mensajero al iniciar la jornada),
 * mantenimientos (preventivo/correctivo, costo, taller, próximo por km y/o fecha), documentos con
 * vencimiento (SOAT, inspección técnica…) y alertas de toda la flota.
 */
#[Group('ADM-06 Flota, capacidad y asignación', weight: 6)]
class FlotaController extends Controller
{
    /** Alertas: documentos vencidos o por vencer, mantenimientos que tocan y vehículos no aptos. */
    #[QueryParameter('vehiculo_id', type: 'int')]
    public function alertas(Request $request): JsonResponse
    {
        $f = $request->validate(['vehiculo_id' => ['sometimes', 'integer']]);
        $alertas = EstadoFlota::alertas($f['vehiculo_id'] ?? null);

        return response()->json(['data' => $alertas, 'meta' => [
            'por_nivel' => $alertas->countBy('nivel'),
            'checklist' => collect(EstadoFlota::CHECKLIST)->map(fn ($t, $c) => ['codigo' => $c, 'texto' => $t])->values(),
        ]]);
    }

    #[QueryParameter('solo_fallas', type: 'bool')]
    public function inspecciones(Request $request, Vehiculo $vehiculo): JsonResponse
    {
        $soloFallas = $request->boolean('solo_fallas');
        $lista = $vehiculo->inspecciones()->with('user:id,name')->when($soloFallas, fn ($q) => $q->where('apto', false))->limit(60)->get();

        return response()->json(['data' => $lista->map(fn ($i) => self::inspeccionJson($i))]);
    }

    public function fotoInspeccion(Vehiculo $vehiculo, InspeccionVehiculo $inspeccion): StreamedResponse
    {
        abort_unless($inspeccion->vehiculo_id === $vehiculo->id && $inspeccion->foto_path && Storage::disk('local')->exists($inspeccion->foto_path), 404);

        return Storage::disk('local')->response($inspeccion->foto_path);
    }

    // ---- Mantenimientos --------------------------------------------------------------------

    public function mantenimientos(Vehiculo $vehiculo): JsonResponse
    {
        $lista = $vehiculo->mantenimientos()->with('creadoPor:id,name')->get();

        return response()->json(['data' => $lista->map(fn ($m) => self::mantenimientoJson($m)), 'meta' => [
            'costo_12_meses' => round((float) $vehiculo->mantenimientos()->where('fecha', '>=', Calendario::dia()->subYear())->sum('costo'), 2),
            'proximo' => EstadoFlota::proximoMantenimiento($vehiculo, EstadoFlota::kmActual($vehiculo)),
        ]]);
    }

    #[BodyParameter('tipo', type: '\'PREVENTIVO\'|\'CORRECTIVO\'', required: true)]
    #[BodyParameter('descripcion', type: 'string', required: true)]
    #[BodyParameter('fecha', type: 'string', description: 'YYYY-MM-DD, no futura.', required: true)]
    #[BodyParameter('km', type: 'int|null', description: 'Odómetro al hacerlo.')]
    #[BodyParameter('costo', type: 'float|null')]
    #[BodyParameter('taller', type: 'string|null')]
    #[BodyParameter('proximo_km', type: 'int|null', description: 'Próximo por km (mayor que km).')]
    #[BodyParameter('proxima_fecha', type: 'string|null', description: 'Próximo por fecha.')]
    public function guardarMantenimiento(Request $request, Vehiculo $vehiculo, ?MantenimientoVehiculo $mantenimiento = null): JsonResponse
    {
        if ($mantenimiento?->exists && $mantenimiento->vehiculo_id !== $vehiculo->id) {
            abort(404);
        }
        $req = $mantenimiento?->exists ? 'sometimes' : 'required';
        $d = $request->validate([
            'tipo' => [$req, Rule::in(['PREVENTIVO', 'CORRECTIVO'])],
            'descripcion' => [$req, 'string', 'max:2000'],
            'fecha' => [$req, 'date', 'before_or_equal:today'],
            'km' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:9999999'],
            'costo' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:99999999'],
            'taller' => ['sometimes', 'nullable', 'string', 'max:120'],
            'proximo_km' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:9999999'],
            'proxima_fecha' => ['sometimes', 'nullable', 'date', 'after:fecha'],
        ], [], ['proximo_km' => 'próximo km', 'proxima_fecha' => 'próxima fecha']);
        $km = array_key_exists('km', $d) ? $d['km'] : $mantenimiento?->km;
        $proximo = array_key_exists('proximo_km', $d) ? $d['proximo_km'] : $mantenimiento?->proximo_km;
        if ($km !== null && $proximo !== null && $proximo <= $km) {
            throw ValidationException::withMessages(['proximo_km' => 'El próximo mantenimiento tiene que ser a más km que este.']);
        }

        if ($mantenimiento?->exists) {
            $mantenimiento->update($d);
        } else {
            $mantenimiento = MantenimientoVehiculo::create([...$d, 'vehiculo_id' => $vehiculo->id, 'created_by' => $request->user()->id]);
        }

        return response()->json(['data' => self::mantenimientoJson($mantenimiento->fresh('creadoPor')), 'estado' => EstadoFlota::estado($vehiculo)], $mantenimiento->wasRecentlyCreated ? 201 : 200);
    }

    public function borrarMantenimiento(Vehiculo $vehiculo, MantenimientoVehiculo $mantenimiento): JsonResponse
    {
        abort_unless($mantenimiento->vehiculo_id === $vehiculo->id, 404);
        $mantenimiento->delete();

        return response()->json(null, 204);
    }

    // ---- Documentos ------------------------------------------------------------------------

    public function documentos(Vehiculo $vehiculo): JsonResponse
    {
        return response()->json(['data' => $vehiculo->documentos()->get()->map(fn ($d) => self::documentoJson($d))]);
    }

    /** Alta/edición; `archivo` (PDF o imagen, multipart) opcional. */
    #[BodyParameter('tipo', type: '\'SOAT\'|\'INSPECCION_TECNICA\'|\'SEGURO\'|\'RUAT\'|\'PERMISO_CIRCULACION\'|\'OTRO\'', required: true)]
    #[BodyParameter('vence_en', type: 'string', description: 'YYYY-MM-DD.', required: true)]
    #[BodyParameter('numero', type: 'string|null')]
    #[BodyParameter('emitido_en', type: 'string|null')]
    #[BodyParameter('observaciones', type: 'string|null')]
    #[BodyParameter('archivo', type: 'file', description: 'PDF, JPG o PNG hasta 5 MB.')]
    public function guardarDocumento(Request $request, Vehiculo $vehiculo, ?DocumentoVehiculo $documento = null): JsonResponse
    {
        if ($documento?->exists && $documento->vehiculo_id !== $vehiculo->id) {
            abort(404);
        }
        $req = $documento?->exists ? 'sometimes' : 'required';
        $d = $request->validate([
            'tipo' => [$req, Rule::in(['SOAT', 'INSPECCION_TECNICA', 'SEGURO', 'RUAT', 'PERMISO_CIRCULACION', 'OTRO'])],
            'vence_en' => [$req, 'date'],
            'numero' => ['sometimes', 'nullable', 'string', 'max:60'],
            'emitido_en' => ['sometimes', 'nullable', 'date', 'before_or_equal:vence_en'],
            'observaciones' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'archivo' => ['sometimes', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
        ]);
        unset($d['archivo']);
        if ($request->hasFile('archivo')) {
            if ($documento?->archivo_path) {
                Storage::disk('local')->delete($documento->archivo_path);
            }
            $d['archivo_path'] = $request->file('archivo')->store("flota/{$vehiculo->id}/documentos", 'local');
        }

        if ($documento?->exists) {
            $documento->update($d);
        } else {
            $documento = DocumentoVehiculo::create([...$d, 'vehiculo_id' => $vehiculo->id]);
        }

        return response()->json(['data' => self::documentoJson($documento->fresh())], $documento->wasRecentlyCreated ? 201 : 200);
    }

    public function archivoDocumento(Vehiculo $vehiculo, DocumentoVehiculo $documento): StreamedResponse
    {
        abort_unless($documento->vehiculo_id === $vehiculo->id && $documento->archivo_path && Storage::disk('local')->exists($documento->archivo_path), 404);

        return Storage::disk('local')->response($documento->archivo_path);
    }

    public function borrarDocumento(Vehiculo $vehiculo, DocumentoVehiculo $documento): JsonResponse
    {
        abort_unless($documento->vehiculo_id === $vehiculo->id, 404);
        if ($documento->archivo_path) {
            Storage::disk('local')->delete($documento->archivo_path);
        }
        $documento->delete();

        return response()->json(null, 204);
    }

    // ---- JSON ------------------------------------------------------------------------------

    public static function inspeccionJson(InspeccionVehiculo $i): array
    {
        return [
            'id' => $i->id, 'jornada_id' => $i->jornada_id, 'realizada_en' => $i->realizada_en?->toIso8601String(),
            'mensajero' => $i->user?->name, 'apto' => $i->apto,
            'checklist' => collect(EstadoFlota::CHECKLIST)->map(fn ($texto, $c) => ['codigo' => $c, 'texto' => $texto, 'ok' => $i->checklist[$c] ?? null])->values(),
            'fallas' => $i->fallas(), 'observaciones' => $i->observaciones, 'con_foto' => (bool) $i->foto_path,
        ];
    }

    public static function mantenimientoJson(MantenimientoVehiculo $m): array
    {
        return [
            'id' => $m->id, 'tipo' => $m->tipo, 'descripcion' => $m->descripcion, 'fecha' => $m->fecha->toDateString(),
            'km' => $m->km, 'costo' => $m->costo !== null ? (float) $m->costo : null, 'taller' => $m->taller,
            'proximo_km' => $m->proximo_km, 'proxima_fecha' => $m->proxima_fecha?->toDateString(),
            'registrado_por' => $m->creadoPor?->name,
        ];
    }

    public static function documentoJson(DocumentoVehiculo $d): array
    {
        $faltan = (int) Calendario::dia()->diffInDays($d->vence_en, false);

        return [
            'id' => $d->id, 'tipo' => $d->tipo, 'numero' => $d->numero, 'emitido_en' => $d->emitido_en?->toDateString(),
            'vence_en' => $d->vence_en->toDateString(), 'dias_para_vencer' => $faltan,
            'estado' => $faltan < 0 ? 'VENCIDO' : ($faltan <= (int) ParametrosEmpresa::valor('flota', 'dias_aviso_documentos') ? 'POR_VENCER' : 'VIGENTE'),
            'observaciones' => $d->observaciones, 'con_archivo' => (bool) $d->archivo_path,
        ];
    }
}
