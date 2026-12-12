<?php

namespace App\Http\Controllers\StageAdmin;

use App\Actions\Reportes\EnviarReporteProgramadoAction;
use App\Http\Controllers\Controller;
use App\Models\ReporteProgramado;
use App\Support\Calendario\Calendario;
use App\Support\Reportes\CatalogoReportes;
use App\Support\Reportes\Reporte;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Dedoc\Scramble\Attributes\Response as OpenApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * StageADMIN · ADM-17 Reportes (solo admin): catálogo, vista previa con filtros, exportar a Excel o
 * PDF, y reportes programados por correo. Filtros comunes: `desde`/`hasta` (default 30 días) más
 * los propios de cada reporte (ver `filtros` en el catálogo).
 */
#[Group('ADM-17 Reportes', weight: 17)]
class ReporteController extends Controller
{
    private const MAX_VISTA_PREVIA = 100;

    public function catalogo(): JsonResponse
    {
        return response()->json(['data' => collect(CatalogoReportes::todos())->map(fn (Reporte $r) => [
            'clave' => $r->clave(), 'nombre' => $r->nombre(), 'descripcion' => $r->descripcion(),
            'columnas' => collect($r->columnas())->map(fn ($t, $c) => ['clave' => $c, 'titulo' => $t])->values(),
            'filtros' => array_keys($r->reglasCompletas()),
        ])->values()]);
    }

    /** Vista previa: columnas, las primeras 100 filas y el resumen. */
    #[QueryParameter('desde', type: 'string', description: 'YYYY-MM-DD (default: hace 29 días).')]
    #[QueryParameter('hasta', type: 'string', description: 'YYYY-MM-DD (default: hoy).')]
    #[QueryParameter('sucursal_id', type: 'int', description: 'Obligatorio si `tablero.ver` vale solo en varias sucursales (con una sola, se usa esa).')]
    public function vistaPrevia(Request $request, string $clave): JsonResponse
    {
        $reporte = $this->reporte($clave);
        $filtros = $this->conSucursal($request, $reporte, $request->validate($reporte->reglasCompletas()));

        $filas = [];
        $hayMas = false;
        foreach ($reporte->filas($filtros) as $fila) {
            if (count($filas) >= self::MAX_VISTA_PREVIA) {
                $hayMas = true;
                break;
            }
            $filas[] = $fila;
        }

        return response()->json(['data' => [
            'reporte' => $reporte->nombre(),
            'columnas' => collect($reporte->columnas())->map(fn ($t, $c) => ['clave' => $c, 'titulo' => $t])->values(),
            'filas' => $filas,
            'hay_mas' => $hayMas,
            'resumen' => $reporte->resumen($filtros),
        ]]);
    }

    /** Descarga en Excel (todas las filas) o PDF (hasta 2000 filas, para imprimir). */
    #[QueryParameter('formato', type: "'xlsx'|'pdf'", description: 'Default xlsx.')]
    #[OpenApiResponse(200, 'Archivo Excel o PDF.', mediaType: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', type: 'string', format: 'binary')]
    #[QueryParameter('sucursal_id', type: 'int', description: 'Obligatorio si `tablero.ver` vale solo en varias sucursales (con una sola, se usa esa).')]
    public function exportar(Request $request, string $clave): BinaryFileResponse
    {
        $reporte = $this->reporte($clave);
        $filtros = $this->conSucursal($request, $reporte, $request->validate([...$reporte->reglasCompletas(), 'formato' => ['sometimes', Rule::in(['xlsx', 'pdf'])]]));
        $formato = $filtros['formato'] ?? 'xlsx';
        unset($filtros['formato']);

        [$ruta, $nombre, $mime] = CatalogoReportes::exportar($reporte, $filtros, $formato);

        return response()->download($ruta, $nombre, ['Content-Type' => $mime])->deleteFileAfterSend();
    }

    // ---- Programados -----------------------------------------------------------------------

    public function programados(Request $request): JsonResponse
    {
        // Con el permiso limitado, solo los programados de sus sucursales.
        $permitidas = $this->sucursalesPermitidas($request, 'tablero.ver');

        return response()->json(['data' => ReporteProgramado::orderBy('reporte')->get()
            ->filter(fn ($p) => $permitidas === null || in_array((int) ($p->filtros['sucursal_id'] ?? 0), $permitidas, true))
            ->map(fn ($p) => $this->programadoJson($p))->values()]);
    }

    #[BodyParameter('reporte', type: 'string', description: 'Clave del catálogo (ej. ventas-por-cliente).', required: true)]
    #[BodyParameter('filtros', type: 'array<string, mixed>|null', description: 'Filtros propios del reporte (el período lo pone la frecuencia). Con `tablero.ver` limitado a algunas sucursales, `filtros.sucursal_id` tiene que ser una de ellas (con una sola, se pone sola).')]
    #[BodyParameter('formato', type: "'xlsx'|'pdf'")]
    #[BodyParameter('frecuencia', type: "'DIARIA'|'SEMANAL'|'MENSUAL'", description: 'DIARIA = ayer; SEMANAL = semana anterior; MENSUAL = mes anterior.', required: true)]
    #[BodyParameter('dia', type: 'int|null', description: 'SEMANAL: 1 (lunes) a 7; MENSUAL: 1 a 28. DIARIA: no va.')]
    #[BodyParameter('destinatarios', type: 'list<string>', description: 'Correos (hasta 10).', required: true)]
    #[BodyParameter('activo', type: 'bool')]
    public function guardarProgramado(Request $request, ?ReporteProgramado $programado = null): JsonResponse
    {
        $req = $programado ? 'sometimes' : 'required';
        $frecuencia = $request->input('frecuencia', $programado?->frecuencia);
        $datos = $request->validate([
            'reporte' => [$req, Rule::in(array_keys(CatalogoReportes::todos()))],
            'filtros' => ['sometimes', 'nullable', 'array'],
            'formato' => ['sometimes', Rule::in(['xlsx', 'pdf'])],
            'frecuencia' => [$req, Rule::in(['DIARIA', 'SEMANAL', 'MENSUAL'])],
            'dia' => [$frecuencia === 'DIARIA' ? 'prohibited' : Rule::requiredIf(! $programado || $request->has('frecuencia')), 'nullable', 'integer',
                $frecuencia === 'SEMANAL' ? 'between:1,7' : 'between:1,28'],
            'destinatarios' => [$req, 'array', 'min:1', 'max:10'],
            'destinatarios.*' => ['email'],
            'activo' => ['sometimes', 'boolean'],
        ], ['dia.prohibited' => 'Un envío diario no lleva día.', 'dia.required' => 'Indicá el día de envío (de la semana o del mes).']);

        if ($frecuencia === 'DIARIA') {
            $datos['dia'] = null;
        }
        if (isset($datos['filtros'])) {
            unset($datos['filtros']['desde'], $datos['filtros']['hasta']); // el período lo define la frecuencia
        }
        if ($programado) {
            $this->exigirPermisoSobreRegistro($request, 'tablero.ver', $this->sucursalDe($programado));
        }
        // Roles por sucursal: un programado de alguien con el permiso limitado lleva una de sus sucursales.
        if ($this->sucursalesPermitidas($request, 'tablero.ver') !== null) {
            $filtros = $datos['filtros'] ?? $programado?->filtros ?? [];
            $filtros['sucursal_id'] = $this->sucursalParaVista($request, 'tablero.ver', $filtros['sucursal_id'] ?? null);
            $this->exigirPermisoEnSucursal($request, 'tablero.ver', $filtros['sucursal_id']);
            $datos['filtros'] = $filtros;
        }

        $programado
            ? $programado->update($datos)
            : $programado = ReporteProgramado::create($datos + ['created_by' => $request->user()->id]);

        return response()->json(['data' => $this->programadoJson($programado->fresh())], $programado->wasRecentlyCreated ? 201 : 200);
    }

    public function eliminarProgramado(Request $request, ReporteProgramado $programado): JsonResponse
    {
        $this->exigirPermisoSobreRegistro($request, 'tablero.ver', $this->sucursalDe($programado));
        $programado->delete();

        return response()->json(['message' => 'Envío programado eliminado.']);
    }

    /** Mandarlo ahora (con el período que le correspondería hoy), para probar. */
    public function enviarAhora(Request $request, ReporteProgramado $programado, EnviarReporteProgramadoAction $accion): JsonResponse
    {
        $this->exigirPermisoSobreRegistro($request, 'tablero.ver', $this->sucursalDe($programado));
        $ok = $accion->enviar($programado, Calendario::dia());

        return response()->json(['data' => [...$this->programadoJson($programado->fresh()), 'enviado' => $ok]], $ok ? 200 : 422);
    }

    /**
     * Roles por sucursal: con el permiso limitado el reporte sale de una de sus sucursales (todos
     * los del catálogo filtran por `sucursal_id`; uno que no lo haga responde 403).
     */
    private function conSucursal(Request $request, Reporte $reporte, array $filtros): array
    {
        $sucursal = $this->sucursalParaVista($request, 'tablero.ver', $filtros['sucursal_id'] ?? null);
        if ($sucursal !== null && ! array_key_exists('sucursal_id', $reporte->reglasCompletas())) {
            abort(response()->json(['message' => 'Este reporte no se puede filtrar por sucursal.', 'codigo' => 'SIN_PERMISO', 'permiso' => 'tablero.ver'], 403));
        }

        return $sucursal !== null ? [...$filtros, 'sucursal_id' => $sucursal] : $filtros;
    }

    private function sucursalDe(ReporteProgramado $p): ?int
    {
        return isset($p->filtros['sucursal_id']) ? (int) $p->filtros['sucursal_id'] : null;
    }

    private function reporte(string $clave): Reporte
    {
        return CatalogoReportes::buscar($clave) ?? abort(404, 'Reporte desconocido.');
    }

    private function programadoJson(ReporteProgramado $p): array
    {
        return [
            'id' => $p->id, 'reporte' => $p->reporte, 'nombre' => CatalogoReportes::buscar($p->reporte)?->nombre(),
            'filtros' => (object) ($p->filtros ?? []), 'formato' => $p->formato, 'frecuencia' => $p->frecuencia, 'dia' => $p->dia,
            'destinatarios' => $p->destinatarios, 'activo' => $p->activo, 'periodo_proximo_envio' => $p->periodo(Calendario::dia()),
            'ultimo_envio_en' => $p->ultimo_envio_en?->toIso8601String(), 'ultimo_error' => $p->ultimo_error,
        ];
    }
}
