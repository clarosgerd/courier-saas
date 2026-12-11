<?php

namespace App\Support\Mensajero;

use App\Actions\CreateGuiaAction;
use App\Actions\Mostrador\AdmitirEnvioAction;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Dispositivo;
use App\Models\Guia;
use App\Models\RangoNumeracion;
use App\Models\Servicio;
use App\Models\Tarea;
use App\Models\User;
use App\Support\Calendario\Calendario;
use App\Support\Log\ModoSimplificado;
use App\Support\Notificaciones\NotificadorGuia;
use App\Support\Pagos\Cupones;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * StageMESSENGER · MSG-13 Guía asistida: el mensajero llena y cobra la guía de un remitente que no
 * usa StageCLI (una persona mayor, alguien sin computadora o sin internet), en un recojo marcado
 * "Guía asistida" o cuando alguien se lo pide en la calle.
 *
 * 1. Remitente por carnet (si no existe, alta en el momento) y por dónde recibe la guía (WhatsApp o SMS).
 * 2. Destinatario y ciudad (o retira en sucursal). 3. Envío: tipo, categoría, piezas, servicio, seguro.
 * 4. "Muéstrale esto al cliente": destino, servicio, fecha estimada y total; firma de conformidad.
 * 5. Cobro (efectivo, QR o cupón) o "Por cobrar al destinatario".
 * Resultado: la guía en "Recogido", el sticker (o el rótulo en modo simplificado) y el aviso al
 * remitente con el número, el enlace de seguimiento y el total.
 */
class GuiaAsistida
{
    public function __construct(
        private AdmitirEnvioAction $admision,
        private EntregasMensajero $entregas,
        private CreateGuiaAction $guias,
        private ModoSimplificado $simple,
    ) {}

    public function buscarRemitente(string $documento): ?Cliente
    {
        $doc = Str::upper(trim($documento));

        return Cliente::where(fn ($q) => $q->where('nro_documento', $doc)->orWhere('nit', $doc))->orderBy('id')->first();
    }

    /** Busca al remitente por su carnet o lo da de alta en el momento (nombre y celular). */
    public function remitente(array $d, User $u): array
    {
        if ($c = $this->buscarRemitente($d['documento'])) {
            return [$c, false];
        }
        if (empty($d['nombre']) || empty($d['celular'])) {
            throw ValidationException::withMessages(['nombre' => 'No hay un cliente con ese carnet: completá nombre y celular para darlo de alta.']);
        }
        $c = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => $d['nombre'], 'celular' => $d['celular'],
            'tipo_documento_codigo' => $d['tipo_documento_codigo'] ?? 'CI', 'nro_documento' => Str::upper(trim($d['documento'])),
            'canal_alta' => 'MOSTRADOR', 'aprobado_por' => $u->id, 'sucursal_id' => $this->sucursalDe($u, null)->id]);
        $c->update(['codigo' => $c->codigo ?? 'CLI-'.str_pad((string) $c->id, 6, '0', STR_PAD_LEFT)]);

        return [$c->fresh(), true];
    }

    /** Paso 4 "Muéstrale esto al cliente": destino, servicio, fecha estimada y total (letra grande). */
    public function cotizar(array $d, User $u): array
    {
        $s = $this->sucursalDe($u, $d['tarea_id'] ?? null);
        $c = $this->admision->cotizar($d, $s);
        $servicio = Servicio::find($d['servicio_id']);
        $destino = ! empty($d['retira_en_sucursal_id'])
            ? 'Retira en '.Branch::whereKey($d['retira_en_sucursal_id'])->value('name')
            : Ciudad::whereKey($d['ciudad_destino_id'])->value('nombre');

        return [
            'destino' => $destino, 'servicio' => $servicio?->nombre, 'fecha_estimada' => app(Calendario::class)->fechaEstimada($servicio, empty($d['retira_en_sucursal_id']) ? ($d['ciudad_destino_id'] ?? null) : Branch::whereKey($d['retira_en_sucursal_id'])->value('ciudad_id')),
            'total' => (float) $c['total'], 'desglose' => collect($c)->only(['flete', 'recargos', 'seguro', 'peso_tarifable_kg'])->all(),
            'tiene_tarifa' => (bool) $c['tiene_tarifa'], 'excede_peso' => $c['excede_peso'],
            'texto_conformidad' => 'Estoy de acuerdo con los datos y el precio',
        ];
    }

    /**
     * Registra la guía con la firma de conformidad, cobra y avisa al remitente.
     *
     * @return array{guia: Guia, cobro: ?array, cupon: ?float, rotulos: ?array}
     */
    public function registrar(array $d, User $u, ?string $dispositivoHeader, UploadedFile $firma): array
    {
        $jornada = $this->entregas->jornada($u);
        $tarea = isset($d['tarea_id']) ? $this->tarea($u, (int) $d['tarea_id']) : $this->recojoAsistidoDe($u, (int) $d['cliente_id']);
        $s = $this->sucursalDe($u, $tarea?->id);
        $cotizacion = $this->admision->cotizar($d, $s);
        if ($cotizacion['excede_peso']) {
            throw ValidationException::withMessages(['piezas' => $cotizacion['excede_peso']]);
        }
        if (! $cotizacion['tiene_tarifa']) {
            throw ValidationException::withMessages(['servicio_id' => 'No hay tarifa vigente para esa ruta y servicio.']);
        }
        $contado = $d['modalidad_pago'] === 'PREPAGO';
        if ($contado && empty($d['cobro']['medio']) && empty($d['cobro']['cupon'])) {
            throw ValidationException::withMessages(['cobro.medio' => 'Indicá cómo paga: efectivo, QR o cupón (o "Por cobrar al destinatario").']);
        }
        $dispositivo = $dispositivoHeader ? Dispositivo::where('identificador', $dispositivoHeader)->where('user_id', $u->id)->where('estado', 'ACTIVO')->first() : null;
        if (! empty($d['numero'])) {
            $dispositivo ?: throw ValidationException::withMessages(['numero' => 'Solo el celular aprobado del mensajero trae su propio número de guía.']);
            RangoNumeracion::usarNumeroDeDispositivo($dispositivo->id, (int) $d['numero']);
        }
        $cliente = Cliente::findOrFail($d['cliente_id']);
        $ruta = $firma->store('conformidad', 'local');

        $r = DB::transaction(function () use ($d, $u, $s, $tarea, $cliente, $dispositivo, $ruta, $contado, $jornada) {
            $destino = ! empty($d['retira_en_sucursal_id']) ? Branch::findOrFail($d['retira_en_sucursal_id'])->ciudad_id : $d['ciudad_destino_id'];
            $g = $this->guias->handle([
                'canal' => $dispositivo ? 'APP' : 'MOSTRADOR', 'recogida' => true, 'numero' => $d['numero'] ?? null,
                'cliente_id' => $cliente->id, 'branch_id' => $s->id, 'servicio_id' => $d['servicio_id'],
                'sender_name' => $cliente->nombre, 'sender_phone' => $cliente->celular ?? '', 'sender_address' => $s->address,
                'recipient_name' => $d['destinatario']['nombre'], 'recipient_phone' => $d['destinatario']['celular'],
                'recipient_address' => $d['destinatario']['direccion'] ?? 'Retira en sucursal', 'recipient_doc' => $d['destinatario']['documento'] ?? null,
                'sucursal_retiro_id' => $d['retira_en_sucursal_id'] ?? null,
                'origin_city' => Ciudad::whereKey($s->ciudad_id)->value('nombre'), 'destination_city' => Ciudad::whereKey($destino)->value('nombre'),
                'piezas' => $d['piezas'], 'modalidad_pago' => $d['modalidad_pago'], 'seguro' => $d['seguro'] ?? null,
            ]);
            $g->update(['asistida' => true, 'aviso_remitente' => $d['aviso_remitente'], 'firma_conformidad_url' => $ruta,
                'conformidad_en' => now()->format('Y-m-d H:i:s'), 'created_by' => $u->id]);
            if ($tarea) {
                DB::table('solicitud_recojo_guia')->insert(['solicitud_id' => $tarea->solicitud_id, 'guia_id' => $g->id]);
            }
            $cupon = null;
            if ($contado && ! empty($d['cobro']['cupon'])) {
                $cupon = (float) app(Cupones::class)->aplicar($d['cobro']['cupon'], $g, $u, $jornada->sucursal_id, null)->importe;
            }
            $resta = round((float) $g->importe_total - (float) ($cupon ?? 0), 2);
            $cobro = null;
            if ($contado && $resta > 0) {
                $medio = $d['cobro']['medio'] ?? throw ValidationException::withMessages(['cobro.medio' => 'El cupón no cubre todo: faltan Bs '.number_format($resta, 2, ',', '.').'.']);
                $cobro = $this->entregas->cobrarItem($g, $u, ['concepto' => 'FLETE', 'importe' => $resta], $medio,
                    isset($d['cobro']['recibido']) ? (float) $d['cobro']['recibido'] : null);
            }

            return ['guia' => $g->fresh(['piezas']), 'cobro' => $cobro, 'cupon' => $cupon];
        });
        $r['rotulos'] = ($s->modo_operacion ?? 'COMPLETO') === 'SIMPLIFICADO' ? $this->simple->rotular($r['guia']) : null;
        app(NotificadorGuia::class)->notificarRemitente($r['guia'], (string) $cliente->celular, $cliente->nombre, $d['aviso_remitente']);

        return $r;
    }

    /** La sucursal del recojo (si viene de uno) o la de la jornada del mensajero. */
    private function sucursalDe(User $u, ?int $tareaId): Branch
    {
        if ($tareaId) {
            return Branch::findOrFail($this->tarea($u, $tareaId)->solicitud->sucursal_id);
        }

        return Branch::findOrFail($this->entregas->jornada($u)->sucursal_id);
    }

    /**
     * Guía hecha desde el atajo del tablero (sin `tarea_id`): si el mensajero tiene abierto un único
     * recojo "Guía asistida" de ese mismo cliente, es para ese recojo y se liga a él.
     */
    private function recojoAsistidoDe(User $u, int $clienteId): ?Tarea
    {
        $abiertos = Tarea::with('solicitud')->where('user_id', $u->id)->where('tipo', 'RECOJO')
            ->whereIn('estado', ['ASIGNADA', 'EN_CAMINO', 'EN_CURSO'])
            ->whereHas('solicitud', fn ($q) => $q->where('guia_asistida', true)->where('cliente_id', $clienteId))
            ->limit(2)->get();

        return $abiertos->count() === 1 ? $abiertos->first() : null;
    }

    private function tarea(User $u, int $id): Tarea
    {
        $t = Tarea::with('solicitud')->where('user_id', $u->id)->where('tipo', 'RECOJO')->find($id)
            ?? abort(response()->json(['message' => 'Ese recojo no es tuyo.', 'codigo' => 'NO_ES_TUYA'], 404));
        if (in_array($t->estado, ['COMPLETADA', 'FALLIDA', 'CANCELADA'], true)) {
            throw ValidationException::withMessages(['tarea_id' => 'Ese recojo ya está cerrado.']);
        }

        return $t;
    }
}
