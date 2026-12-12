<?php

namespace App\Http\Controllers\Mensajero;

use App\Http\Controllers\Controller;
use App\Models\Tarea;
use App\Support\Calendario\Calendario;
use App\Support\Mensajero\EntregasMensajero;
use App\Support\Mensajero\TareasMensajero;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * StageMESSENGER · MSG-08 Escáner, MSG-09 Entrega y prueba de entrega, MSG-10 Cobro, MSG-11 Entrega fallida.
 *
 * Orden en la app: leer las piezas → (si hay COLLECT o COD) cobrar → entregar con receptor, fotos,
 * firma y GPS. Sin conexión: cada acción con `Idempotency-Key` y la hora real en `ocurrido_en`.
 */
#[Group('MSG-08/11 Entrega, cobro y entrega fallida', weight: 8)]
class EntregaController extends Controller
{
    public function __construct(private EntregasMensajero $entregas, private TareasMensajero $tareas) {}

    /**
     * "Entregar" (multipart). `receptor`: DESTINATARIO, AUTORIZADO u OTRO (con `nombre`, `documento` y
     * `relacion`); asegurado: solo DESTINATARIO con `documento` y `foto_documento`. `piezas`: los códigos
     * leídos (todas). `fotos[]` (mín. 1) con `foto_tipo` PERSONA o PUERTA; `firma` (salvo PUERTA).
     * Lejos del punto: 422 `LEJOS_DEL_PUNTO` → mandar `motivo_distancia`. Con cobro pendiente: 422
     * `COBRO_PENDIENTE`.
     */
    public function entregar(Request $request, int $tarea): JsonResponse
    {
        $t = $this->propia($request, $tarea);
        $d = $request->validate([
            'receptor' => ['required', Rule::in(EntregasMensajero::RECEPTORES)],
            'nombre' => ['nullable', 'string', 'max:150'], 'documento' => ['nullable', 'string', 'max:20'], 'relacion' => ['nullable', 'string', 'max:40'],
            'piezas' => ['required', 'array', 'min:1'], 'piezas.*' => ['string', 'max:40'],
            'fotos' => ['required', 'array', 'min:1', 'max:5'], 'fotos.*' => ['image', 'max:6144'],
            'foto_tipo' => ['required', Rule::in(['PERSONA', 'PUERTA'])],
            'firma' => ['nullable', 'image', 'max:2048'], 'foto_documento' => ['nullable', 'image', 'max:6144'],
            'lat' => ['required', 'numeric', 'between:-90,90'], 'lng' => ['required', 'numeric', 'between:-180,180'],
            'motivo_distancia' => ['nullable', 'string', 'max:200'],
            /** Máx. 300 (chips: "Recibió el portero", "Paquete con golpe externo", "Cliente revisó el contenido"). */
            'observaciones' => ['nullable', 'string', 'max:300'],
            'ocurrido_en' => ['nullable', 'date'],
        ]);
        $this->entregas->entregar($t, $request->user(), $d, $request->file('fotos', []), $request->file('firma'), $request->file('foto_documento'));

        return response()->json(['data' => $this->resultado($t)]);
    }

    /** MSG-10: cobrar en efectivo (`recibido` → cambio) o por QR (muestra el QR; el estado se consulta). */
    public function cobrar(Request $request, int $tarea): JsonResponse
    {
        $t = $this->propia($request, $tarea);
        $d = $request->validate([
            'concepto' => ['required', Rule::in(['FLETE', 'COD'])], 'medio' => ['required', Rule::in(['EFECTIVO', 'QR', 'CUPON'])],
            'recibido' => ['required_if:medio,EFECTIVO', 'nullable', 'numeric', 'min:0'],
            /** Código del cupón (medio CUPON, solo el flete): lo que no cubre queda pendiente para otro medio. */
            'cupon' => ['required_if:medio,CUPON', 'nullable', 'string', 'max:20'],
        ]);
        $r = $this->entregas->cobrar($t, $request->user(), $d['concepto'], $d['medio'], isset($d['recibido']) ? (float) $d['recibido'] : null, $d['cupon'] ?? null);

        return response()->json(['data' => $r + ['pendiente' => $this->tareas->porCobrar($t->guia->fresh())]], 201);
    }

    /** Estado del QR del cobro: ESPERANDO, PAGADO ("Pago recibido"), VENCIDO o ANULADO. */
    public function estadoQr(Request $request, int $tarea, string $codigo): JsonResponse
    {
        $t = $this->propia($request, $tarea);

        return response()->json(['data' => $this->entregas->estadoQr($t, $codigo) + ['pendiente' => $this->tareas->porCobrar($t->guia->fresh())]]);
    }

    /** MSG-11 (multipart): `motivo` (código de `GET /mensajero/motivos`), `foto` de la fachada, `nota`, `llame`. */
    public function fallida(Request $request, int $tarea): JsonResponse
    {
        $t = $this->propia($request, $tarea);
        $d = $request->validate([
            'motivo' => ['required', 'string', 'exists:motivo_no_entrega,codigo'], 'foto' => ['required', 'image', 'max:6144'],
            'nota' => ['nullable', 'string', 'max:300'], 'llame' => ['sometimes', 'boolean'],
            'lat' => ['nullable', 'numeric', 'between:-90,90'], 'lng' => ['nullable', 'numeric', 'between:-180,180'], 'ocurrido_en' => ['nullable', 'date'],
        ]);
        $this->entregas->fallida($t, $request->user(), $d + ['llame' => $request->boolean('llame')], $request->file('foto'));

        return response()->json(['data' => $this->resultado($t)]);
    }

    /** Motivos de entrega fallida. */
    public function motivos(): JsonResponse
    {
        return response()->json(['data' => EntregasMensajero::motivos()]);
    }

    private function resultado(Tarea $t): array
    {
        $t->refresh();

        return ['tarea_id' => $t->id, 'estado' => $t->estado, 'guia' => $t->guia->numero, 'guia_estado' => $t->guia->fresh()->estado,
            'hora' => Calendario::localONull($t->getRawOriginal('atendida_en')) ?? ''];
    }

    private function propia(Request $request, int $id): Tarea
    {
        $t = Tarea::with('guia')->where('user_id', $request->user()->id)->where('tipo', 'ENTREGA')->find($id);
        if (! $t) {
            abort(response()->json(['message' => 'Esa entrega no es tuya.', 'codigo' => 'NO_ES_TUYA'], 404));
        }

        return $t;
    }
}
