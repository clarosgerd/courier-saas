<?php

namespace App\Http\Controllers\Mensajero;

use App\Http\Controllers\StageAdmin\MostradorController;
use App\Models\Branch;
use App\Models\Cliente;
use App\Models\Dispositivo;
use App\Support\Mensajero\EntregasMensajero;
use App\Support\Mensajero\GuiaAsistida;
use App\Support\Mensajero\MostradorMovil;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * StageMESSENGER · MSG-13 Guía asistida: llenar y cobrar la guía de un remitente que no usa StageCLI,
 * en un recojo con el chip "Guía asistida" (`tarea_id`) o cuando alguien lo pide en la calle.
 *
 * Paso 1 remitente por carnet (o alta en el momento) · pasos 2 y 3 destinatario y envío (mismo cuerpo
 * que `POST /mostrador/cotizar`) · paso 4 "Muéstrale esto al cliente" (`/cotizacion`) y firma de
 * conformidad · paso 5 cobro (efectivo, QR o cupón) o "Por cobrar al destinatario" (COLLECT). La
 * sucursal es la del recojo o la de la jornada del mensajero. Sticker: `GET /mensajero/guias/{guia}/etiqueta`.
 */
#[Group('MSG-13 Guía asistida', weight: 13)]
class GuiaAsistidaController extends MostradorController
{
    /**
     * Catálogos de los pasos 2 y 3 (también del recojo sin pre-guía): ciudades con sucursal (y las
     * frecuentes de su sucursal), servicios, tipos de envío, categorías y los rangos del celular para
     * numerar sin conexión. La app los guarda para trabajar sin señal.
     */
    public function opciones(Request $request, MostradorMovil $movil): JsonResponse
    {
        $u = $request->user();
        $sucursal = Branch::findOrFail(app(EntregasMensajero::class)->jornada($u)->sucursal_id);
        $id = trim((string) $request->header('X-Dispositivo'));
        $dispositivo = $id === '' ? null : Dispositivo::where('identificador', $id)->where('user_id', $u->id)->where('estado', 'ACTIVO')->first();

        return response()->json(['data' => $movil->inicio($sucursal, $dispositivo)]);
    }

    /** Paso 1: buscar al remitente por carnet (completa nombre y celular). */
    #[QueryParameter('documento', type: 'string', required: true)]
    public function buscarRemitente(Request $request, GuiaAsistida $asistida): JsonResponse
    {
        $d = $request->validate(['documento' => ['required', 'string', 'max:20']]);
        $c = $asistida->buscarRemitente($d['documento']);

        return response()->json(['data' => ['encontrado' => (bool) $c, 'cliente' => $c ? $this->remitenteJson($c) : null]]);
    }

    /** Paso 1: alta en el momento (carnet, nombre y celular); si el carnet ya existe, devuelve ese cliente. */
    public function remitente(Request $request, GuiaAsistida $asistida): JsonResponse
    {
        $d = $request->validate(['documento' => ['required', 'string', 'max:20'], 'nombre' => ['nullable', 'string', 'max:150'],
            'celular' => ['nullable', 'string', 'max:20'], 'tipo_documento_codigo' => ['nullable', Rule::exists('tipo_documento', 'codigo')]]);
        [$c, $nuevo] = $asistida->remitente($d, $request->user());

        return response()->json(['data' => $this->remitenteJson($c) + ['nuevo' => $nuevo]], $nuevo ? 201 : 200);
    }

    /** Paso 4 "Muéstrale esto al cliente": destino, servicio, fecha estimada y total, con el texto de conformidad. */
    #[BodyParameter('tarea_id', type: 'int|null', description: 'El recojo con chip "Guía asistida", si viene de uno.')]
    #[BodyParameter('cliente_id', type: 'int', required: true)]
    #[BodyParameter('servicio_id', type: 'int', required: true)]
    #[BodyParameter('destinatario', type: 'array{nombre: string, celular: string, direccion?: string|null}', required: true)]
    #[BodyParameter('ciudad_destino_id', type: 'int|null')]
    #[BodyParameter('retira_en_sucursal_id', type: 'int|null')]
    #[BodyParameter('piezas', type: 'list<array{peso_kg: float, tipo_envio?: string|null, categoria?: string|null}>', required: true)]
    #[BodyParameter('modalidad_pago', type: '\'PREPAGO\'|\'COLLECT\'', required: true)]
    public function cotizacion(Request $request, GuiaAsistida $asistida): JsonResponse
    {
        $d = $this->datos($request, false);

        return response()->json(['data' => $asistida->cotizar($d, $request->user())]);
    }

    /**
     * "Confirmar y cobrar" (multipart, idempotente): el envío, la `firma` de conformidad (obligatoria),
     * `aviso_remitente` (WHATSAPP o SMS), el cobro (PREPAGO: `cobro.medio` EFECTIVO con `recibido` o QR,
     * y/o `cobro.cupon`) o COLLECT, y `numero` si el celular la numeró sin conexión.
     */
    #[BodyParameter('tarea_id', type: 'int|null')]
    #[BodyParameter('cliente_id', type: 'int', required: true)]
    #[BodyParameter('servicio_id', type: 'int', required: true)]
    #[BodyParameter('destinatario', type: 'array{nombre: string, celular: string, direccion?: string|null}', required: true)]
    #[BodyParameter('ciudad_destino_id', type: 'int|null')]
    #[BodyParameter('piezas', type: 'list<array{peso_kg: float, tipo_envio?: string|null, categoria?: string|null}>', required: true)]
    #[BodyParameter('modalidad_pago', type: '\'PREPAGO\'|\'COLLECT\'', required: true)]
    #[BodyParameter('aviso_remitente', type: '\'WHATSAPP\'|\'SMS\'', required: true)]
    #[BodyParameter('firma', type: 'file', required: true)]
    #[BodyParameter('cobro', type: 'array{medio?: string, recibido?: float|null, cupon?: string|null}|null')]
    #[BodyParameter('numero', type: 'int|null')]
    public function store(Request $request, GuiaAsistida $asistida): JsonResponse
    {
        $d = $this->datos($request, true);
        $r = $asistida->registrar($d, $request->user(), $request->header('X-Dispositivo'), $request->file('firma'));
        $g = $r['guia'];

        return response()->json(['data' => [
            'guia' => ['id' => $g->id, 'numero' => $g->numero, 'estado' => $g->estado, 'modalidad_pago' => $g->modalidad_pago,
                'importe_total' => (float) $g->importe_total, 'piezas' => $g->piezas->sortBy('nro_pieza')->pluck('codigo')->values(),
                /** Con el id, para imprimir una sola etiqueta o usar el sticker del kit (MSG-14/22). */
                'piezas_detalle' => $g->piezas->sortBy('nro_pieza')->map(fn ($p) => ['id' => $p->id, 'codigo' => $p->codigo, 'nro' => (int) $p->nro_pieza])->values()],
            /** Efectivo (con el cambio) o QR (a mostrar en pantalla; `GET /mensajero/tareas/{tarea}/recojo/guias/{guia}/cobros/{codigo}` o por la guía). */
            'cobro' => $r['cobro'],
            'cupon' => $r['cupon'] !== null ? ['importe' => $r['cupon']] : null,
            'etiqueta_zpl_url' => route('tenant.mensajero.recojo.etiqueta', $g->id),
            /** Modo simplificado: lo que se escribe en el sobre (no se imprime). */
            'rotulos' => $r['rotulos'],
            'aviso_remitente' => $g->aviso_remitente,
        ]], 201);
    }

    private function datos(Request $request, bool $final): array
    {
        $u = $request->user();
        $extra = $request->validate([
            'tarea_id' => ['nullable', 'integer'],
            'modalidad_pago' => ['required', Rule::in(['PREPAGO', 'COLLECT'])],
            ...($final ? [
                'aviso_remitente' => ['required', Rule::in(['WHATSAPP', 'SMS'])],
                'firma' => ['required', 'image', 'max:4096'],
                'numero' => ['nullable', 'integer', 'min:1'],
            ] : []),
        ], ['firma.required' => 'Falta la firma del remitente ("Estoy de acuerdo con los datos y el precio").']);
        $sucursal = Branch::findOrFail(app(EntregasMensajero::class)->jornada($u)->sucursal_id);

        return $this->validarEnvio($request, $sucursal, conCobro: $final) + $extra;
    }

    private function remitenteJson(Cliente $c): array
    {
        return ['id' => $c->id, 'nombre' => $c->nombre, 'celular' => $c->celular, 'documento' => $c->nro_documento ?? $c->nit,
            'puede_enviar' => ! in_array($c->estado, ['BLOQUEADO', 'RECHAZADO', 'INACTIVO'], true)];
    }
}
