<?php

namespace App\Support\Cli;

use App\Actions\CreateGuiaAction;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\ClienteUsuario;
use App\Models\Contacto;
use App\Models\CuentaCorrienteMov;
use App\Models\Direccion;
use App\Models\Guia;
use App\Models\Servicio;
use App\Models\SolicitudRecojo;
use App\Models\VentanaRecojo;
use App\Support\Calendario\Calendario;
use App\Support\Clientes\CreditoCliente;
use App\Support\ParametrosEmpresa;
use App\Support\Tarifas\CotizadorEnvio;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * StageCLI · CLI-05 a 08: la pre-guía del cliente, de los 4 pasos del asistente a la guía.
 *
 * 1. Remitente y recojo: "Recójanlo en mi dirección" (fecha + ventana, o "incluir en mi recojo
 *    programado") o "Lo llevo a una sucursal".
 * 2. Destinatario: frecuente o nuevo (se guarda en la libreta), entrega en dirección o en sucursal,
 *    horario de entrega opcional.
 * 3. Piezas, servicio, seguro y opciones (por cobrar, contra entrega, cambios del destinatario).
 * 4. Pago: QR ahora, al mensajero en el recojo, por cobrar al destinatario o a crédito.
 *
 * Al confirmar: la guía nace PRE (canal WEB) y, con recojo, `fn_confirmar_preguia` la suma a la
 * solicitud de recojo de ese lugar y horario (o crea una) y la pasa a RAS "Por recoger". El trigger
 * de `solicitud_recojo` rechaza un horario fuera de las ventanas que el courier asignó al cliente.
 */
class PreGuiaCliente
{
    /** Franjas cuando el cliente no tiene ventanas asignadas. */
    public const FRANJAS = [['codigo' => 'MANANA', 'desde' => '08:00', 'hasta' => '13:00'], ['codigo' => 'TARDE', 'desde' => '14:00', 'hasta' => '19:00']];

    public function __construct(
        private LibretaCliente $libreta,
        private CotizadorEnvio $cotizador,
        private CreateGuiaAction $guias,
    ) {}

    // ---- Paso 1: opciones de recojo ---------------------------------------------------------

    /** Primer día con recojo: hoy, o mañana si ya pasó la hora de corte (con el motivo). */
    public function primeraFecha(): array
    {
        $corte = (string) ParametrosEmpresa::valor('operacion', 'hora_corte_recojos');
        $despues = now(Calendario::ZONA)->format('H:i') >= $corte;

        return [
            'fecha' => ($despues ? Calendario::dia()->addDay() : Calendario::dia())->toDateString(),
            'motivo' => $despues ? "Ya pasó la hora de corte de recojos ({$corte}): el primer recojo disponible es mañana." : null,
        ];
    }

    /**
     * Horarios de recojo de una dirección para un día: las ventanas que asignó el courier (si el
     * cliente tiene) o las franjas mañana/tarde; y el recojo programado de ese día si ya existe.
     */
    public function opcionesRecojo(Cliente $cliente, Direccion $direccion, string $fecha): array
    {
        $dia = Carbon::parse($fecha);
        $vigentes = VentanaRecojo::where('cliente_id', $cliente->id)->where('activa', true)
            ->where('vigente_desde', '<=', $fecha)->where(fn ($q) => $q->whereNull('vigente_hasta')->orWhere('vigente_hasta', '>=', $fecha))->get();
        $conVentanas = $vigentes->isNotEmpty();
        $ahora = now(Calendario::ZONA)->format('H:i');
        $esHoy = $dia->toDateString() === Calendario::hoy();

        $horarios = $conVentanas
            ? $vigentes->filter(fn (VentanaRecojo $v) => in_array($dia->isoWeekday(), $v->dias_semana, true) && ($v->direccion_id === null || $v->direccion_id === $direccion->id))
                ->map(fn (VentanaRecojo $v) => ['codigo' => "V{$v->id}", 'tipo' => $v->tipo, 'desde' => substr((string) $v->hora_desde, 0, 5), 'hasta' => substr((string) $v->hora_hasta, 0, 5)])
            : collect(self::FRANJAS)->map(fn ($f) => [...$f, 'tipo' => 'FRANJA']);
        $horarios = $horarios->filter(fn ($h) => ! $esHoy || $h['hasta'] > $ahora)->sortBy('desde')->values();

        $programado = SolicitudRecojo::where('cliente_id', $cliente->id)->where('direccion_id', $direccion->id)->where('origen', 'PROGRAMADO')
            ->whereIn('estado', ['PUBLICADA', 'ACEPTADA', 'ASIGNADA'])
            ->whereRaw("(ventana_desde AT TIME ZONE 'UTC')::date = ?", [$fecha])->first();

        return [
            'fecha' => $fecha,
            /** VENTANAS: solo las asignadas por el courier; FRANJAS: mañana o tarde. */
            'modo' => $conVentanas ? 'VENTANAS' : 'FRANJAS',
            'horarios' => $horarios,
            /** "Tienes recojo programado hoy de 16:00 a 17:00 en Almacén": `recojo.programado = true` lo usa. */
            'recojo_programado' => $programado ? [
                'solicitud_id' => $programado->id,
                'desde' => substr((string) $programado->getRawOriginal('ventana_desde'), 11, 5),
                'hasta' => substr((string) $programado->getRawOriginal('ventana_hasta'), 11, 5),
            ] : null,
        ];
    }

    // ---- Validar y confirmar ----------------------------------------------------------------

    /**
     * Resuelve los datos del asistente (direcciones, destinatario, ventana) y calcula la tarifa, sin
     * crear nada. Lo usan "validar" (paso a paso) y "confirmar".
     */
    public function preparar(Cliente $cliente, ClienteUsuario $usuario, array $d): array
    {
        $servicio = Servicio::paraCliente($cliente)->find($d['servicio_id'])
            ?? throw ValidationException::withMessages(['servicio_id' => 'Ese servicio no está disponible.']);

        // Paso 1: recojo o sucursal.
        $recojo = null;
        if ($d['entrega_courier'] === 'RECOJO') {
            /** @var Direccion|null $dirRecojo */
            $dirRecojo = $this->libreta->consulta($cliente)->where('sirve_recojo', true)->find($d['recojo']['direccion_id'])
                ?? throw ValidationException::withMessages(['recojo.direccion_id' => 'Elige una de tus direcciones de recojo.']);
            $recojo = $this->ventanaRecojo($cliente, $dirRecojo, $d['recojo']);
            $ciudadOrigen = (int) $dirRecojo->ciudad_id;
            $sucursalOrigen = Branch::where('ciudad_id', $ciudadOrigen)->where('activa', true)->orderByRaw("tipo = 'OFICINA' desc")->orderBy('id')->first();
            $direccionOrigenTexto = $this->texto($dirRecojo);
        } else {
            $sucursalOrigen = Branch::where('activa', true)->find($d['sucursal_origen_id'])
                ?? throw ValidationException::withMessages(['sucursal_origen_id' => 'Elige la sucursal donde lo vas a dejar.']);
            $ciudadOrigen = (int) $sucursalOrigen->ciudad_id;
            $direccionOrigenTexto = "Lo deja en sucursal {$sucursalOrigen->name}";
            $dirRecojo = null;
        }

        // Paso 2: destinatario y entrega.
        $dest = $d['destinatario'];
        $contacto = ! empty($dest['contacto_id'])
            ? (Contacto::where('cliente_id', $cliente->id)->find($dest['contacto_id']) ?? throw ValidationException::withMessages(['destinatario.contacto_id' => 'Ese destinatario no está en tu libreta.']))
            : null;
        $entrega = $d['entrega'];
        $sucursalRetiro = null;
        $dirEntrega = null;
        $punto = null;
        if (! empty($entrega['sucursal_id'])) {
            $sucursalRetiro = Branch::where('activa', true)->find($entrega['sucursal_id']) ?? throw ValidationException::withMessages(['entrega.sucursal_id' => 'Esa sucursal no está disponible.']);
            $ciudadDestino = (int) $sucursalRetiro->ciudad_id;
            $direccionDestinoTexto = "Retira en sucursal {$sucursalRetiro->name}";
        } elseif (! empty($entrega['direccion_id'])) {
            $dirEntrega = $this->libreta->delCliente($cliente)->find($entrega['direccion_id'])
                ?? throw ValidationException::withMessages(['entrega.direccion_id' => 'Esa dirección no está en tu libreta.']);
            $ciudadDestino = (int) $dirEntrega->ciudad_id;
            $punto = $this->coordenadas($dirEntrega);
            $direccionDestinoTexto = $this->texto($dirEntrega);
        } else {
            $nueva = $entrega['direccion'];
            $ciudadDestino = (int) $nueva['ciudad_id'];
            // Sin punto (carga masiva con advertencia): el courier la ubica antes de salir a entregar.
            $punto = isset($nueva['lat'], $nueva['lng']) ? [(float) $nueva['lng'], (float) $nueva['lat']] : null;
            $direccionDestinoTexto = trim($nueva['calle'].' '.($nueva['numero'] ?? '')).(! empty($nueva['zona_barrio']) ? ", {$nueva['zona_barrio']}" : '');
        }

        // Paso 3: seguro y opciones.
        if (! empty($d['seguro']) && ! $servicio->admite_seguro) {
            throw ValidationException::withMessages(['seguro' => "El servicio {$servicio->nombre} no admite seguro."]);
        }
        if (! empty($d['seguro']) && empty($dest['documento']) && empty($contacto?->nro_documento)) {
            throw ValidationException::withMessages(['destinatario.documento' => 'Un envío asegurado se entrega solo con el CI del destinatario: indicalo.']);
        }
        if (! empty($entrega['ventana']) && ! $servicio->permite_ventana_entrega) {
            throw ValidationException::withMessages(['entrega.ventana' => "El servicio {$servicio->nombre} no permite elegir horario de entrega."]);
        }

        // Paso 4: pago → modalidad del cobro.
        $medio = $d['pago']['medio'];
        $cod = (float) ($d['monto_cod'] ?? 0) > 0;
        if ($cod && $medio === 'POR_COBRAR') {
            throw ValidationException::withMessages(['pago.medio' => 'Con contra entrega el flete no puede ir por cobrar: pagalo con QR, al mensajero o a crédito.']);
        }
        $modalidad = match (true) {
            $cod => 'COD',
            $medio === 'POR_COBRAR' => 'COLLECT',
            $medio === 'CREDITO' => 'CREDITO',
            default => 'PREPAGO',
        };
        if ($medio === 'MENSAJERO' && ! $recojo) {
            $medio = 'SUCURSAL'; // lo deja en la sucursal: paga ahí
        }

        $cotizacion = $this->cotizador->cotizar([
            'cliente' => $cliente, 'servicio' => $servicio, 'ciudad_origen_id' => $ciudadOrigen, 'ciudad_destino_id' => $ciudadDestino,
            'sucursal_origen' => $sucursalOrigen, 'direccion_entrega_id' => $dirEntrega?->id,
            'punto_entrega' => $punto ? sprintf('SRID=4326;POINT(%F %F)', $punto[0], $punto[1]) : null,
            'piezas' => $d['piezas'], 'modalidad_pago' => $modalidad, 'monto_cod' => $d['monto_cod'] ?? 0, 'seguro' => $d['seguro'] ?? null,
        ]);
        if ($cotizacion['excede_peso']) {
            throw ValidationException::withMessages(['piezas' => $cotizacion['excede_peso']]);
        }
        if (! $cotizacion['tiene_tarifa']) {
            throw ValidationException::withMessages(['servicio_id' => "El servicio {$servicio->nombre} no hace esa ruta."]);
        }
        if ($medio === 'CREDITO') {
            if (! $usuario->puede_credito) {
                throw ValidationException::withMessages(['pago.medio' => 'Tu usuario no puede enviar a la cuenta corriente de la empresa.']);
            }
            CreditoCliente::exigir($cliente, $cotizacion['total'], 'pago.medio');
        }

        return compact('servicio', 'recojo', 'dirRecojo', 'sucursalOrigen', 'ciudadOrigen', 'direccionOrigenTexto', 'contacto', 'sucursalRetiro',
            'dirEntrega', 'punto', 'ciudadDestino', 'direccionDestinoTexto', 'medio', 'modalidad', 'cotizacion');
    }

    /** Confirma: guarda en la libreta lo pedido, crea la guía (y el recojo) y, a crédito, el cargo. */
    public function confirmar(Cliente $cliente, ClienteUsuario $usuario, array $d): Guia
    {
        $p = $this->preparar($cliente, $usuario, $d);

        return DB::transaction(function () use ($cliente, $usuario, $d, $p) {
            $dest = $d['destinatario'];
            $entrega = $d['entrega'];
            $contacto = $p['contacto'];
            $dirEntrega = $p['dirEntrega'];

            // "Guardar en mis destinatarios" (marcada por defecto).
            if (! $contacto && ($dest['guardar'] ?? true)) {
                $contacto = Contacto::create([
                    'cliente_id' => $cliente->id, 'cliente_usuario_id' => $usuario->id, 'nombre' => $dest['nombre'], 'celular' => $dest['celular'],
                    'empresa' => $dest['empresa'] ?? null, 'email' => $dest['email'] ?? null,
                    'tipo_documento_codigo' => ! empty($dest['documento']) ? 'CI' : null, 'nro_documento' => $dest['documento'] ?? null,
                ]);
            }
            if (! $dirEntrega && ! empty($entrega['direccion']) && $contacto && ($entrega['guardar_direccion'] ?? true)) {
                $dirEntrega = $this->libreta->guardar($cliente, $usuario, $entrega['direccion'], contacto: $contacto);
            }

            $servicio = $p['servicio'];
            $asegurado = ! empty($d['seguro']);
            $ventana = $entrega['ventana'] ?? null;
            $guia = $this->guias->handle([
                'canal' => 'WEB',
                'cliente_id' => $cliente->id,
                'cliente_usuario_id' => $usuario->id,
                'branch_id' => $p['sucursalOrigen']?->id,
                'servicio_id' => $servicio->id,
                'sender_name' => $d['remitente']['nombre'] ?? $usuario->nombre,
                'sender_phone' => $d['remitente']['celular'] ?? ($usuario->celular ?? $cliente->celular ?? ''),
                'sender_address' => $p['direccionOrigenTexto'],
                'recipient_name' => $dest['nombre'] ?? $contacto?->nombre,
                'recipient_phone' => $dest['celular'] ?? $contacto?->celular,
                'recipient_address' => $p['direccionDestinoTexto'],
                'recipient_doc' => $dest['documento'] ?? $contacto?->nro_documento,
                'contacto_destino_id' => $contacto?->id,
                'direccion_entrega_id' => $dirEntrega?->id,
                'punto_entrega' => $p['punto'],
                'sucursal_retiro_id' => $p['sucursalRetiro']?->id,
                'origin_city' => Ciudad::whereKey($p['ciudadOrigen'])->value('nombre'),
                'destination_city' => Ciudad::whereKey($p['ciudadDestino'])->value('nombre'),
                'piezas' => $d['piezas'],
                'modalidad_pago' => $p['modalidad'],
                'cod_amount' => $d['monto_cod'] ?? 0,
                'seguro' => $asegurado ? $d['seguro'] : null,
                'direccion_recojo_id' => $p['dirRecojo']?->id,
                'recojo_ventana_desde' => $p['recojo']['desde'] ?? null,
                'recojo_ventana_hasta' => $p['recojo']['hasta'] ?? null,
                'ventana_desde' => $ventana ? "{$ventana['fecha']} {$ventana['desde']}:00" : null,
                'ventana_hasta' => $ventana ? "{$ventana['fecha']} {$ventana['hasta']}:00" : null,
                // Asegurado o servicio que no lo permite: los cambios del destinatario no se ofrecen.
                'permite_cambios_destinatario' => ($d['permite_cambios'] ?? true) && ! $asegurado && ($servicio->permite_cambio_fecha || $servicio->permite_cambio_lugar),
                'medio_pago_previsto' => $p['medio'],
                'imprime_mensajero' => (bool) ($d['imprime_mensajero'] ?? false),
                'nota_recojo' => $d['recojo']['nota'] ?? null,
                'factura_datos' => $d['factura'] ?? null,
                'descripcion' => collect($d['piezas'])->pluck('descripcion')->filter()->implode(', ') ?: null,
            ]);

            if ($p['modalidad'] === 'CREDITO') {
                CuentaCorrienteMov::create([
                    'cliente_id' => $cliente->id, 'tipo' => 'CARGO', 'guia_id' => $guia->id, 'importe' => $guia->importe_total,
                    'vence_en' => now()->addDays((int) $cliente->dias_credito)->toDateString(),
                    'descripcion' => "Guía {$guia->numero}", 'fecha' => now(),
                ]);
            }

            return $guia;
        });
    }

    /**
     * Ventana de recojo pedida → [desde, hasta] (hora de pared). "Incluir en mi recojo programado"
     * usa la del recojo fijo de ese día; si no, la fecha (no antes del primer día disponible) y el
     * horario elegidos.
     *
     * @return array{desde: string, hasta: string, programado: bool}
     */
    private function ventanaRecojo(Cliente $cliente, Direccion $direccion, array $r): array
    {
        $primera = $this->primeraFecha();
        $fecha = $r['fecha'] ?? $primera['fecha'];
        if ($fecha < $primera['fecha']) {
            throw ValidationException::withMessages(['recojo.fecha' => $primera['motivo'] ?? 'Esa fecha ya pasó.']);
        }
        if (! empty($r['programado'])) {
            $prog = $this->opcionesRecojo($cliente, $direccion, $fecha)['recojo_programado']
                ?? throw ValidationException::withMessages(['recojo.programado' => 'No tienes recojo programado ese día en esa dirección.']);

            return ['desde' => "{$fecha} {$prog['desde']}:00", 'hasta' => "{$fecha} {$prog['hasta']}:00", 'programado' => true];
        }
        if (empty($r['desde']) || empty($r['hasta'])) {
            throw ValidationException::withMessages(['recojo.desde' => 'Elige el horario del recojo.']);
        }
        $ofrecido = collect($this->opcionesRecojo($cliente, $direccion, $fecha)['horarios'])
            ->contains(fn ($h) => $h['desde'] <= $r['desde'] && $h['hasta'] >= $r['hasta']);
        if (! $ofrecido || $r['hasta'] <= $r['desde']) {
            throw ValidationException::withMessages(['recojo.desde' => 'Ese horario no está disponible para recojo ese día.']);
        }

        return ['desde' => "{$fecha} {$r['desde']}:00", 'hasta' => "{$fecha} {$r['hasta']}:00", 'programado' => false];
    }

    /** @return array{0: float, 1: float} [lng, lat] */
    private function coordenadas(Direccion $d): array
    {
        $r = DB::selectOne('select ST_X(punto::geometry) as lng, ST_Y(punto::geometry) as lat from direccion where id = ?', [$d->id]);

        return [(float) $r->lng, (float) $r->lat];
    }

    private function texto(Direccion $d): string
    {
        return trim(trim($d->calle.' '.($d->numero ?? '')).($d->piso_depto ? ", {$d->piso_depto}" : '').($d->zona_barrio ? ", {$d->zona_barrio}" : ''));
    }
}
