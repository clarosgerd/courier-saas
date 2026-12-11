<?php

namespace App\Http\Controllers\Mensajero;

use App\Http\Controllers\StageAdmin\MostradorController;
use App\Models\Despacho;
use App\Models\Dispositivo;
use App\Models\Guia;
use App\Support\Log\DespachosPdf;
use App\Support\Mensajero\EtiquetasZpl;
use App\Support\Mensajero\MostradorMovil;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * StageMESSENGER · MSG-20/21 Mostrador móvil: la sucursal pequeña o la agencia (Sucre, Potosí) que
 * atiende al público con un celular y una impresora térmica Bluetooth. Se activa por el rol del
 * usuario (permiso `mostrador.movil`): la barra inferior muestra Nueva guía, Guías del día, Despacho,
 * Caja y Más.
 *
 * Remitente (buscar o alta en línea), cotización y caja son los del mostrador:
 * `GET|POST /mostrador/clientes`, `POST /mostrador/cotizar`, `GET /mostrador/caja` y
 * `POST /mostrador/caja/cerrar`. La sucursal de trabajo es la del usuario (o `sucursal_id`).
 */
#[Group('MSG-20/21 Mostrador móvil', weight: 20)]
class MostradorMovilController extends MostradorController
{
    /** Datos del formulario: sucursal (y su modo), ciudades frecuentes, servicios, tipos de envío, categorías y la numeración del celular. */
    #[QueryParameter('sucursal_id', type: 'int', description: 'Si el usuario tiene varias sucursales o ninguna.')]
    public function inicio(Request $request, MostradorMovil $movil): JsonResponse
    {
        return response()->json(['data' => $movil->inicio($this->sucursal($request), $this->dispositivo($request))]);
    }

    /** "Escanear talonario": valida el número de la guía en papel (de esta sucursal, talonario activo, sin usar). */
    #[QueryParameter('sucursal_id', type: 'int')]
    public function talonario(Request $request, int $numero, MostradorMovil $movil): JsonResponse
    {
        return response()->json(['data' => $movil->talonario($this->sucursal($request), $numero)]);
    }

    /**
     * "Registrar e imprimir" (idempotente: la app reintenta lo que guardó sin conexión). Mismo cuerpo que
     * `POST /mostrador/admisiones`, más `numero`: el de la guía de talonario escaneada (canal TALONARIO) o
     * el que asignó el celular con su rango sin conexión (canal MOSTRADOR_MOVIL). En modo simplificado
     * devuelve `rotulos`: lo que se escribe en el sobre en vez de imprimir.
     */
    #[BodyParameter('numero', type: 'int|null', description: 'Número de talonario o del rango del celular; sin él, numeración automática.')]
    #[BodyParameter('cliente_id', type: 'int', required: true)]
    #[BodyParameter('servicio_id', type: 'int', required: true)]
    #[BodyParameter('destinatario', type: 'array{nombre: string, celular: string, direccion?: string|null}', required: true)]
    #[BodyParameter('ciudad_destino_id', type: 'int|null')]
    #[BodyParameter('retira_en_sucursal_id', type: 'int|null')]
    #[BodyParameter('piezas', type: 'list<array{peso_kg: float, tipo_envio?: string|null, categoria?: string|null}>', required: true)]
    #[BodyParameter('modalidad_pago', type: '\'PREPAGO\'|\'COLLECT\'|\'COD\'|\'CREDITO\'', required: true)]
    #[BodyParameter('cobro', type: 'array{medio?: string, recibido?: float|null, referencia?: string|null, cupon?: string|null}|null', description: 'Efectivo, QR en pantalla o cupón.')]
    public function registrar(Request $request, MostradorMovil $movil): JsonResponse
    {
        $sucursal = $this->sucursal($request);
        $extra = $request->validate(['numero' => ['nullable', 'integer', 'min:1']]);
        $datos = $this->validarEnvio($request, $sucursal, conCobro: true) + $extra;
        $r = $movil->registrar($datos, $sucursal, $request->user(), $this->dispositivo($request));
        $json = $this->admisionJson($r);
        $json['guia']['canal'] = $r['guia']->canal;
        // Con el id de cada pieza: reimprimir una sola o usar el sticker del kit (MSG-14/22).
        $json['guia']['piezas_detalle'] = $r['guia']->piezas->sortBy('nro_pieza')->map(fn ($p) => ['id' => $p->id, 'codigo' => $p->codigo, 'nro' => (int) $p->nro_pieza])->values();

        return response()->json(['data' => $json + [
            /** ZPL de los stickers para la impresora Bluetooth (10 × 10 o 10 × 15). */
            'etiqueta_zpl_url' => route('tenant.mensajero.mostrador.guias.etiqueta', $r['guia']->id),
            /** Modo simplificado: lo que se escribe en el sobre (no se imprime). */
            'rotulos' => $r['rotulos'],
        ]], 201);
    }

    /** "Guías del día" de la sucursal. */
    #[QueryParameter('sucursal_id', type: 'int')]
    #[QueryParameter('fecha', type: 'string', description: 'Y-m-d. Default hoy.')]
    public function guias(Request $request, MostradorMovil $movil): JsonResponse
    {
        $f = $request->validate(['fecha' => ['nullable', 'date_format:Y-m-d']]);

        return response()->json(['data' => $movil->guiasDelDia($this->sucursal($request), $f['fecha'] ?? now()->setTimezone(MostradorMovil::ZONA)->toDateString())]);
    }

    /** ZPL de los stickers de una guía de la sucursal (todas las piezas o `pieza_id`). */
    #[QueryParameter('sucursal_id', type: 'int')]
    #[QueryParameter('pieza_id', type: 'string')]
    public function etiqueta(Request $request, string $guia, EtiquetasZpl $zpl): Response
    {
        $s = $this->sucursal($request);
        $g = Guia::whereKey($guia)->where('sucursal_origen_id', $s->id)->firstOrFail();
        $f = $request->validate(['pieza_id' => ['sometimes', 'uuid']]);
        $g->piezas()->when($f['pieza_id'] ?? null, fn ($q, $p) => $q->whereKey($p))->whereIn('etiqueta_estado', ['PENDIENTE', 'IMPRESA'])->update(['etiqueta_impresa' => true]);

        return response($zpl->generar($g, $f['pieza_id'] ?? null), 200, ['Content-Type' => 'text/plain; charset=utf-8',
            'Content-Disposition' => "inline; filename=\"guia-{$g->numero}.zpl\""]);
    }

    /** MSG-21 "Despacho del día": guías listas para despachar por destino final (todas marcadas) y las de número a mano aparte. */
    #[QueryParameter('sucursal_id', type: 'int')]
    public function porDespachar(Request $request, MostradorMovil $movil): JsonResponse
    {
        return response()->json(['data' => $movil->porDespachar($this->sucursal($request))]);
    }

    /**
     * "Emitir despacho": transportista, guía o boleta del bus y hora de salida; con las guías marcadas
     * (todas si no vienen) arma los manifiestos por destino final, emite y da salida. Modo completo:
     * `lecturas` con cada bulto leído ("aviso si falta alguna"); modo simplificado: `contado`
     * ("Entrego 4 bultos"). Devuelve el despacho y el PDF para compartir por WhatsApp o imprimir.
     */
    public function emitirDespacho(Request $request, MostradorMovil $movil): JsonResponse
    {
        $s = $this->sucursal($request);
        $d = $request->validate([
            'transportista_id' => ['required', 'integer', Rule::exists('transportista', 'id')->where('activo', true)],
            'guia_transportista' => ['nullable', 'string', 'max:40'],
            /** Hora de La Paz, `Y-m-d H:i`. */
            'salida_en' => ['required', 'date_format:Y-m-d H:i'],
            'entregado_a' => ['nullable', 'string', 'max:150'],
            'guias' => ['nullable', 'array'], 'guias.*' => ['uuid'],
            'lecturas' => ['nullable', 'array'], 'lecturas.*' => ['string', 'max:40'],
            'contado' => ['nullable', 'integer', 'min:0', 'max:100000'],
        ]);
        $despacho = $movil->emitirDespacho($s, $d, $request->user());

        return response()->json(['data' => $this->despachoJson($despacho)], 201);
    }

    /** Manifiestos del despacho en PDF (para compartir por WhatsApp al transportista y a la oficina de destino). */
    #[QueryParameter('sucursal_id', type: 'int')]
    public function pdf(Request $request, int $despacho, DespachosPdf $pdf): Response
    {
        $s = $this->sucursal($request);

        return $pdf->respuesta(Despacho::whereKey($despacho)->where('sucursal_origen_id', $s->id)->firstOrFail());
    }

    private function despachoJson(Despacho $d): array
    {
        $d->load(['transportista:id,nombre', 'sucursalDestino:id,abreviatura', 'manifiestos.sucursalDestino:id,abreviatura']);

        return [
            'id' => $d->id, 'numero' => $d->numero, 'estado' => $d->estado, 'transportista' => $d->transportista?->nombre,
            'guia_transportista' => $d->guia_transportista, 'destino' => $d->sucursalDestino?->abreviatura,
            'salida_en' => substr((string) $d->getRawOriginal('salida_en'), 0, 16),
            'manifiestos' => $d->manifiestos->map(fn ($m) => ['numero' => $m->numero, 'destino' => $m->sucursalDestino?->abreviatura,
                'piezas' => $m->items()->count()])->values(),
            'pdf_url' => route('tenant.mensajero.mostrador.despachos.pdf', $d->id),
        ];
    }

    private function dispositivo(Request $request): ?Dispositivo
    {
        $id = trim((string) $request->header('X-Dispositivo'));

        return $id === '' ? null : Dispositivo::where('identificador', $id)->where('user_id', $request->user()->id)->where('estado', 'ACTIVO')->first();
    }
}
