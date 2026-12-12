<?php

namespace App\Support\Mensajero;

use App\Actions\Facturacion\FacturarCobroAction;
use App\Events\GuiaStatusChanged;
use App\Models\CobroQr;
use App\Models\Guia;
use App\Models\Pago;
use App\Models\Pieza;
use App\Models\Tarea;
use App\Models\User;
use App\Support\Log\AlmacenLog;
use App\Support\Log\PosicionesMensajero;
use App\Support\Notificaciones\AvisoDosParadas;
use App\Support\Pagos\CobrosQr;
use App\Support\Pagos\Cupones;
use App\Support\ParametrosEmpresa;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * StageMESSENGER · MSG-08 Escáner, MSG-09 Entrega y prueba de entrega, MSG-10 Cobro y MSG-11 Entrega
 * fallida.
 *
 * Entrega: se leen todas las piezas; quién recibe (el destinatario, la persona autorizada u otra
 * persona con nombre, CI y relación; en un envío asegurado solo el destinatario, con CI y foto del
 * documento); mínimo una foto (persona que recibe o puerta con el paquete) y la firma; GPS, con motivo
 * si está a más de `operacion.radio_pod_metros` del punto. No se termina con un cobro pendiente.
 * Queda el intento ENTREGADO, el evento ENT por pieza (con la evidencia) y la tarea COMPLETADA.
 *
 * Cobro: efectivo (recibido y cambio) o QR (el cliente lo escanea; "Pago recibido" al confirmarse).
 * El envío por cobrar se factura como en el mostrador; el contra entrega es del remitente.
 *
 * Fallida: motivo, foto de la fachada, nota y "Llamé al destinatario"; intento FALLIDO, evento NEN
 * (sale solo el WhatsApp de intento fallido) y la tarea FALLIDA (en rojo en el tablero).
 */
class EntregasMensajero
{
    public const RECEPTORES = ['DESTINATARIO', 'AUTORIZADO', 'OTRO'];

    public function __construct(private TareasMensajero $tareas, private AlmacenLog $almacen, private CobrosQr $cobrosQr) {}

    /**
     * @param  array{receptor: string, nombre?: ?string, documento?: ?string, relacion?: ?string, piezas: list<string>, foto_tipo: string,
     *   lat: float, lng: float, motivo_distancia?: ?string, observaciones?: ?string, ocurrido_en?: ?string}  $d
     * @param  list<UploadedFile>  $fotos
     */
    public function entregar(Tarea $t, User $u, array $d, array $fotos, ?UploadedFile $firma, ?UploadedFile $fotoDocumento): void
    {
        $this->exigirEntregable($t);
        $g = $t->guia;
        $jornada = $this->jornada($u);
        if ($pendiente = $this->tareas->porCobrar($g)) {
            abort(response()->json(['message' => 'Falta cobrar: '.collect($pendiente)->map(fn ($c) => "{$c['nombre']} Bs ".number_format($c['importe'], 2))->implode(', ').'.',
                'codigo' => 'COBRO_PENDIENTE', 'cobros' => $pendiente], 422));
        }
        $codigos = Pieza::where('guia_id', $g->id)->whereNotIn('estado', ['ENT', 'ANU'])->pluck('codigo')->all();
        $faltan = array_diff($codigos, $d['piezas']);
        if ($faltan) {
            throw ValidationException::withMessages(['piezas' => 'Faltan leer: '.implode(', ', $faltan).'.']);
        }
        if ($ajenas = array_diff($d['piezas'], $codigos)) {
            throw ValidationException::withMessages(['piezas' => 'No son de esta entrega: '.implode(', ', $ajenas).'.']);
        }
        $receptor = $this->receptor($g, $d, $fotoDocumento);
        if ($d['foto_tipo'] !== 'PUERTA' && ! $firma) {
            throw ValidationException::withMessages(['firma' => 'Falta la firma de quien recibe.']);
        }
        $distancia = $this->distancia($t, (float) $d['lat'], (float) $d['lng']);
        $radio = (int) ParametrosEmpresa::valor('operacion', 'radio_pod_metros');
        if ($distancia !== null && $distancia > $radio && empty($d['motivo_distancia'])) {
            abort(response()->json(['message' => 'Estás lejos del punto de entrega: indica el motivo.', 'codigo' => 'LEJOS_DEL_PUNTO',
                'distancia_m' => (int) round($distancia), 'errors' => ['motivo_distancia' => ['Estás lejos del punto de entrega: indica el motivo.']]], 422));
        }
        $cuando = $this->cuando($d['ocurrido_en'] ?? null);

        DB::transaction(function () use ($t, $u, $g, $d, $fotos, $firma, $fotoDocumento, $receptor, $distancia, $jornada, $cuando) {
            $dir = "pod/{$g->id}";
            $evidencia = array_filter([
                'fotos' => array_map(fn (UploadedFile $f) => $f->store($dir, 'local'), $fotos), 'foto_tipo' => $d['foto_tipo'],
                'firma' => $firma?->store($dir, 'local'), 'foto_documento' => $fotoDocumento?->store($dir, 'local'),
                'receptor' => $receptor, 'observaciones' => $d['observaciones'] ?? null, 'motivo_distancia' => $d['motivo_distancia'] ?? null,
                'distancia_m' => $distancia !== null ? (int) round($distancia) : null,
            ], fn ($v) => $v !== null);
            DB::table('intento_entrega')->insert([
                'modo' => 'DOMICILIO', 'tarea_id' => $t->id, 'atendido_por' => $u->id, 'guia_id' => $g->id, 'resultado' => 'ENTREGADO',
                'observaciones' => $d['observaciones'] ?? null, 'receptor_nombre' => $receptor['nombre'], 'receptor_doc' => $receptor['documento'],
                'receptor_parentesco' => $receptor['relacion'], 'punto' => DB::raw(sprintf("ST_GeogFromText('POINT(%F %F)')", $d['lng'], $d['lat'])),
                'distancia_m' => $distancia !== null ? round($distancia, 1) : null, 'ocurrido_en' => $cuando,
            ]);
            foreach (Pieza::with('guia')->where('guia_id', $g->id)->whereNotIn('estado', ['ENT', 'ANU'])->get() as $p) {
                $p->guia->eventos()->create(['pieza_id' => $p->id, 'estado' => 'ENT', 'ocurrido_en' => $cuando, 'user_id' => $u->id, 'sucursal_id' => $jornada->sucursal_id,
                    'punto' => [(float) $d['lng'], (float) $d['lat']], 'referencia' => $evidencia, 'descripcion' => 'Entregado a '.$receptor['nombre']]);
            }
            $this->sincronizar($g);
            $t->update(['estado' => 'COMPLETADA', 'atendida_en' => $cuando, 'cerrada_en' => now()->format('Y-m-d H:i:s')]);
        });
        app(AvisoDosParadas::class)->evaluar($t->ruta_id);
    }

    /**
     * Cobro en efectivo (con el cambio) o un QR para que el cliente pague.
     *
     * @return array{concepto: string, medio: string, importe: float, cambio?: float, pago_id?: int, qr?: array}
     */
    public function cobrar(Tarea $t, User $u, string $concepto, string $medio, ?float $recibido, ?string $cupon = null): array
    {
        $this->exigirEntregable($t);
        $item = collect($this->tareas->porCobrar($t->guia))->firstWhere('concepto', $concepto)
            ?? throw ValidationException::withMessages(['concepto' => 'No hay nada pendiente de cobrar por ese concepto.']);

        return $this->cobrarItem($t->guia, $u, $item, $medio, $recibido, $cupon);
    }

    /**
     * Cobra un ítem pendiente de una guía (en la entrega o en el recojo).
     *
     * @param  array{concepto: string, importe: float}  $item
     */
    public function cobrarItem(Guia $g, User $u, array $item, string $medio, ?float $recibido, ?string $cupon = null): array
    {
        $concepto = $item['concepto'];
        $jornada = $this->jornada($u);
        if ($medio === 'CUPON') {
            // ADM-24: el cupón paga el flete (no el contra entrega); lo que no cubre se cobra con otro medio.
            if ($concepto !== 'FLETE') {
                throw ValidationException::withMessages(['medio' => 'El cupón paga el envío, no el valor contra entrega.']);
            }
            $pago = app(Cupones::class)->aplicar((string) $cupon ?: throw ValidationException::withMessages(['cupon' => 'Escribí o escaneá el código del cupón.']),
                $g, $u, $jornada->sucursal_id);
            $pago->update(['jornada_id' => $jornada->id]);

            return ['concepto' => 'FLETE', 'medio' => 'CUPON', 'importe' => (float) $pago->importe, 'pago_id' => $pago->id,
                'resta' => max(0.0, round($item['importe'] - (float) $pago->importe, 2))];
        }
        if ($medio === 'EFECTIVO') {
            if ($recibido === null || $recibido + 0.001 < $item['importe']) {
                throw ValidationException::withMessages(['recibido' => 'Lo recibido no alcanza: son Bs '.number_format($item['importe'], 2).'.']);
            }
            $pago = DB::transaction(function () use ($g, $u, $concepto, $item, $jornada) {
                $pago = Pago::create(['cliente_id' => $g->cliente_id, 'guia_id' => $g->id, 'concepto' => $concepto, 'medio' => 'EFECTIVO', 'importe' => $item['importe'],
                    'estado' => 'CONFIRMADO', 'cobrado_por' => $u->id, 'jornada_id' => $jornada->id, 'sucursal_id' => $jornada->sucursal_id, 'pagado_en' => now()]);
                if ($concepto === 'FLETE') {
                    $this->facturar($g, (float) $item['importe'], $u, $jornada->sucursal_id);
                }

                return $pago;
            });

            return ['concepto' => $concepto, 'medio' => 'EFECTIVO', 'importe' => $item['importe'], 'cambio' => round($recibido - $item['importe'], 2), 'pago_id' => $pago->id];
        }
        $cobro = $this->cobrosQr->emitir($g->cliente, $g, $concepto === 'COD' ? 'COD' : 'GUIA', $item['importe']);
        $cobro->update(['cobrado_por' => $u->id, 'jornada_id' => $jornada->id]);

        return ['concepto' => $concepto, 'medio' => 'QR', 'importe' => $item['importe'], 'qr' => $this->cobrosQr->json($cobro->fresh())];
    }

    /** Estado del QR ("Esperando pago…" → "Pago recibido"). */
    public function estadoQr(Tarea $t, string $codigo): array
    {
        $cobro = CobroQr::where('codigo', $codigo)->where('guia_id', $t->guia_id)->firstOrFail();

        return $this->cobrosQr->json($this->cobrosQr->actualizar($cobro));
    }

    /** @param  array{motivo: string, nota?: ?string, llame?: bool, lat?: ?float, lng?: ?float, ocurrido_en?: ?string}  $d */
    public function fallida(Tarea $t, User $u, array $d, UploadedFile $foto): void
    {
        $this->exigirEntregable($t);
        $g = $t->guia;
        $jornada = $this->jornada($u);
        $motivo = DB::table('motivo_no_entrega')->where('codigo', $d['motivo'])->first() ?? throw ValidationException::withMessages(['motivo' => 'Motivo desconocido.']);
        $cuando = $this->cuando($d['ocurrido_en'] ?? null);
        $tienePunto = isset($d['lat'], $d['lng']);

        DB::transaction(function () use ($t, $u, $g, $d, $foto, $motivo, $jornada, $cuando, $tienePunto) {
            $evidencia = array_filter(['foto_fachada' => $foto->store("pod/{$g->id}", 'local'), 'motivo' => $motivo->codigo, 'nota' => $d['nota'] ?? null,
                'llamada' => ! empty($d['llame']) ? ['registrada_en' => $cuando] : null], fn ($v) => $v !== null);
            DB::table('intento_entrega')->insert([
                'modo' => 'DOMICILIO', 'tarea_id' => $t->id, 'atendido_por' => $u->id, 'guia_id' => $g->id, 'resultado' => 'FALLIDO', 'motivo_id' => $motivo->id,
                'observaciones' => $d['nota'] ?? null, 'ocurrido_en' => $cuando,
                'punto' => $tienePunto ? DB::raw(sprintf("ST_GeogFromText('POINT(%F %F)')", $d['lng'], $d['lat'])) : null,
                'distancia_m' => $tienePunto && ($m = $this->distancia($t, (float) $d['lat'], (float) $d['lng'])) !== null ? round($m, 1) : null,
            ]);
            foreach (Pieza::with('guia')->where('guia_id', $g->id)->whereNotIn('estado', ['ENT', 'ANU'])->get() as $p) {
                $p->guia->eventos()->create(['pieza_id' => $p->id, 'estado' => 'NEN', 'ocurrido_en' => $cuando, 'user_id' => $u->id, 'sucursal_id' => $jornada->sucursal_id,
                    'punto' => $tienePunto ? [(float) $d['lng'], (float) $d['lat']] : null, 'referencia' => $evidencia, 'descripcion' => mb_substr('No se pudo entregar: '.$motivo->descripcion, 0, 200)]);
            }
            $g->increment('intentos_entrega');
            $this->sincronizar($g->fresh());
            $t->update(['estado' => 'FALLIDA', 'observaciones' => $motivo->codigo, 'atendida_en' => $cuando, 'cerrada_en' => now()->format('Y-m-d H:i:s')]);
        });
        app(AvisoDosParadas::class)->evaluar($t->ruta_id);
    }

    /** Motivos de entrega fallida (con su ícono en la app). */
    public static function motivos(): array
    {
        return DB::table('motivo_no_entrega')->orderBy('id')->get(['codigo', 'descripcion', 'reprogramable'])->map(fn ($m) => (array) $m)->all();
    }

    private function receptor(Guia $g, array $d, ?UploadedFile $fotoDocumento): array
    {
        if ($g->asegurado) {
            if ($d['receptor'] !== 'DESTINATARIO' || empty($d['documento']) || ! $fotoDocumento) {
                throw ValidationException::withMessages(['receptor' => 'Envío asegurado: solo lo recibe el destinatario, con su CI y foto del documento.']);
            }
        }

        // Otra persona: nombre, CI y relación (se valida antes del match: el analizador de PHP Tools
        // de VS Code no entiende un `throw` dentro de un ternario en una rama de `match`).
        if (! in_array($d['receptor'], ['DESTINATARIO', 'AUTORIZADO'], true) && (empty($d['nombre']) || empty($d['documento']) || empty($d['relacion']))) {
            throw ValidationException::withMessages(['nombre' => 'Otra persona: nombre, CI y relación son obligatorios.']);
        }

        return match ($d['receptor']) {
            'DESTINATARIO' => ['tipo' => 'DESTINATARIO', 'nombre' => $g->destinatario['nombre'] ?? 'Destinatario', 'documento' => $d['documento'] ?? ($g->destinatario['documento'] ?? null), 'relacion' => null],
            'AUTORIZADO' => (function () use ($g) {
                $a = DB::table('solicitud_cambio_entrega')->where('guia_id', $g->id)->where('tipo', 'AUTORIZADO')->where('estado', 'APLICADA')->latest('solicitado_en')->first()
                    ?? throw ValidationException::withMessages(['receptor' => 'El destinatario no autorizó a nadie.']);

                return ['tipo' => 'AUTORIZADO', 'nombre' => $a->autorizado_nombre, 'documento' => $a->autorizado_doc, 'relacion' => $a->autorizado_relacion];
            })(),
            default => ['tipo' => 'OTRO', 'nombre' => $d['nombre'], 'documento' => $d['documento'], 'relacion' => $d['relacion']],
        };
    }

    private function facturar(Guia $g, float $importe, User $u, ?int $sucursal): void
    {
        $c = $g->cliente;
        (new FacturarCobroAction)->facturar($g, $importe, $g->factura_datos, [
            'cliente_id' => $c?->id, 'nit_ci' => $c ? ($c->tipo_persona === 'CORPORATIVO' ? $c->nit : ($c->nit ?: $c->nro_documento)) : null,
            'razon_social' => $c ? ($c->razon_social ?: $c->nombre) : null,
        ], $u, $sucursal, 'EFECTIVO');
    }

    private function distancia(Tarea $t, float $lat, float $lng): ?float
    {
        $p = DB::selectOne('select ST_Y(punto::geometry) as lat, ST_X(punto::geometry) as lng from tarea where id = ?', [$t->id]);

        return $p?->lat !== null ? PosicionesMensajero::metros((float) $p->lat, (float) $p->lng, $lat, $lng) : null;
    }

    public function sincronizar(Guia $g): void
    {
        $estados = Pieza::where('guia_id', $g->id)->distinct()->pluck('estado');
        if ($estados->count() === 1 && $estados->first() !== $g->estado) {
            $anterior = $g->estado;
            $g->update(['estado' => $estados->first()]);
            GuiaStatusChanged::dispatch($g->fresh(), $anterior);
        }
    }

    public function jornada(User $u): object
    {
        return DB::table('jornada')->where('user_id', $u->id)->where('estado', 'ABIERTA')->latest('id')->first()
            ?? throw ValidationException::withMessages(['jornada' => 'Iniciá la jornada.']);
    }

    private function exigirEntregable(Tarea $t): void
    {
        if ($t->tipo !== 'ENTREGA' || ! in_array($t->estado, TareasMensajero::ACTIVA, true)) {
            throw ValidationException::withMessages(['tarea' => 'Esta parada ya no está pendiente de entrega.']);
        }
        Pieza::exigirNoRetenida($t->guia_id);
    }

    /** Hora real del celular (sin conexión) o ahora; en hora de pared UTC, como el resto de la app. */
    public function cuando(?string $iso): string
    {
        return ($iso ? Carbon::parse($iso) : now())->utc()->format('Y-m-d H:i:s');
    }
}
