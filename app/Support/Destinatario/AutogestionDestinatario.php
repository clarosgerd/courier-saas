<?php

namespace App\Support\Destinatario;

use App\Actions\Mostrador\EntregarEnVentanillaAction;
use App\Actions\RegistrarCambioEntregaAction;
use App\Models\Branch;
use App\Models\Calificacion;
use App\Models\Ciudad;
use App\Models\CobroQr;
use App\Models\Contacto;
use App\Models\Direccion;
use App\Models\EnlaceDestinatario;
use App\Models\Guia;
use App\Models\SolicitudCambioEntrega;
use App\Support\Calendario\Calendario;
use App\Support\Cli\CodigoAcceso;
use App\Support\Pagos\CobrosQr;
use App\Support\ParametrosEmpresa;
use App\Support\Tarifas\TarifaResolver;
use App\Support\Web\SitioPublico;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Autogestión del destinatario (DST-02 a DST-08), desde el enlace que le llega por WhatsApp.
 *
 * - Cambiar la fecha (próximos días hábiles, franja mañana o tarde) o dejar instrucciones: directo.
 * - Cambiar el lugar (otra dirección de la misma ciudad o retiro en una sucursal) o autorizar a otra
 *   persona: antes confirma que es él con un código por WhatsApp al celular del enlace (DST-03); si el
 *   envío es asegurado, además con los 3 últimos dígitos de su CI. La verificación dura 30 minutos.
 * - Si la dirección nueva cae en una zona con recargo, el cambio queda PENDIENTE_PAGO con un QR; al
 *   pagarse se aplica solo (`CobrosQr::confirmarCambio`).
 * - Las reglas de fondo (remitente que no permite cambios, servicio, asegurado → aprobación) las
 *   aplica `fn_valida_cambio_destinatario()` en la base.
 * - Entregado: puede calificar una vez (DST-08); la nota cuenta para el puntaje del mensajero.
 *
 * Los errores que la app tiene que distinguir salen con `codigo` (ver `error()`).
 */
class AutogestionDestinatario
{
    public const VERIFICACION_MIN = 30;

    public const FRANJAS = ['MANANA' => '08:00–13:00', 'TARDE' => '14:00–19:00'];

    public const RELACIONES = ['FAMILIAR', 'VECINO', 'PORTERO', 'COMPANERO_TRABAJO', 'OTRO'];

    public const ETIQUETAS_BUENAS = ['PUNTUAL', 'AMABLE', 'BUEN_ESTADO'];

    public const ETIQUETAS_MALAS = ['LLEGO_TARDE', 'PAQUETE_DANADO', 'NO_AVISARON'];

    private const CERRADOS = ['RUT', 'ENT', 'DEV', 'ANU'];

    public function __construct(
        private CodigoAcceso $codigos,
        private CobrosQr $cobros,
        private RegistrarCambioEntregaAction $registrar,
        private TarifaResolver $tarifas,
    ) {}

    /** DST-02: lo que ve el destinatario al abrir el enlace. */
    public function estado(EnlaceDestinatario $enlace): array
    {
        $g = $enlace->guia->loadMissing('servicio', 'eventos');
        $s = $g->servicio;
        $cerrado = $this->motivoCambiosCerrados($g);
        $pendiente = SolicitudCambioEntrega::where('guia_id', $g->id)->whereIn('estado', ['PENDIENTE_PAGO', 'PENDIENTE_APROBACION'])->latest('id')->first();
        $ultimoFecha = SolicitudCambioEntrega::where('guia_id', $g->id)->where('tipo', 'FECHA')->where('estado', 'APLICADA')->latest('id')->first();
        $calificacion = Calificacion::where('guia_id', $g->id)->where('origen', 'DESTINATARIO')->first();

        return [
            'numero' => $g->numero,
            'estado' => $g->estado,
            'recipient_name' => $g->destinatario['nombre'] ?? null,
            'remitente' => $g->remitente['nombre'] ?? null,
            'piezas' => $g->piezas()->count(),
            'fecha_estimada' => $g->fecha_estimada,
            /** Último cambio de fecha aplicado (la fecha y franja que eligió el destinatario). */
            'fecha_elegida' => $ultimoFecha ? ['fecha' => $ultimoFecha->nueva_fecha?->toDateString(), 'franja' => $ultimoFecha->nueva_franja] : null,
            'asegurado' => (bool) $g->asegurado,
            /** Lo que se paga al recibir (envío por cobrar o contra entrega), en Bs. */
            'monto_a_pagar' => round(array_sum(app(EntregarEnVentanillaAction::class)->pendienteDeCobro($g)), 2),
            'puede_pedir_cambios' => $cerrado === null,
            /** Por qué no (p. ej. "Tu paquete ya está en camino; habla con tu mensajero"). */
            'motivo_cambios_cerrados' => $cerrado,
            'permite_cambio_fecha' => $s?->permite_cambio_fecha ?? true,
            'permite_cambio_lugar' => $s?->permite_cambio_lugar ?? true,
            /** Falso en envíos asegurados: "Solo tú puedes recibir este envío". */
            'permite_autorizado' => ! $g->asegurado && ($s?->permite_autorizado ?? true),
            'max_dias_reprogramar' => $s?->max_dias_reprogramar,
            'fechas_disponibles' => $this->fechasDisponibles($g),
            'franjas' => collect(self::FRANJAS)->map(fn ($h, $c) => ['codigo' => $c, 'horario' => $h])->values(),
            /** Ya confirmó con el código: puede cambiar el lugar o la persona sin pedir otro. */
            'verificado' => $enlace->verificado(),
            /** En envíos asegurados la verificación pide también los 3 últimos dígitos del CI. */
            'verificacion_pide_ci' => (bool) $g->asegurado,
            'cambio_pendiente' => $pendiente ? $this->cambioJson($pendiente) : null,
            'puede_calificar' => $g->estado === 'ENT' && ! $calificacion,
            'calificacion' => $calificacion ? ['estrellas' => $calificacion->estrellas, 'etiquetas' => $calificacion->etiquetas, 'comentario' => $calificacion->comentario] : null,
            'events' => $g->eventos->map(fn ($e) => ['estado' => $e->estado, 'ocurrido_en' => $e->ocurrido_en]),
        ];
    }

    /** DST-05: sucursales de la ciudad de destino donde puede retirar (con horario de hoy y mapa). */
    public function sucursales(Guia $g): array
    {
        $ids = $this->sucursalesDeRetiro($g)->pluck('id')->all();
        $codigo = Ciudad::whereKey($g->ciudad_destino_id)->value('codigo');

        return [
            'sucursales' => collect(app(SitioPublico::class)->sucursales($codigo, false))->whereIn('id', $ids)->values()->all(),
            /** "Tienes N días para retirarlo; luego queda en custodia". */
            'dias_para_retirar' => (int) ParametrosEmpresa::valor('operacion', 'custodia_dias_gratis'),
        ];
    }

    /** DST-03 (paso 1): manda el código al celular del enlace. */
    public function pedirCodigo(EnlaceDestinatario $enlace): array
    {
        $this->exigirNoBloqueado($enlace->celular);
        if (($espera = $this->codigos->esperaReenvio($enlace->celular)) > 0) {
            $this->error("Esperá {$espera} segundos para pedir otro código.", 'OTP_REENVIO', 429, ['segundos' => $espera]);
        }
        $otp = $this->codigos->emitir('DESTINATARIO', $enlace->celular, null, ['enlace_id' => $enlace->id]);

        return [
            'solicitud' => $otp->solicitud,
            'celular' => CodigoAcceso::enmascarar($enlace->celular),
            'vence_en_segundos' => CodigoAcceso::VIGENCIA_MIN * 60,
            'reenviar_en_segundos' => CodigoAcceso::REENVIO_SEG,
            'pide_ci' => (bool) $enlace->guia->asegurado,
        ];
    }

    /** DST-03 (paso 2): confirma el código (y el CI si es asegurado) y deja el enlace verificado 30 minutos. */
    public function verificar(EnlaceDestinatario $enlace, string $solicitud, string $codigo, ?string $ci): array
    {
        $this->exigirNoBloqueado($enlace->celular);
        [$otp, $motivo, $quedan] = $this->codigos->verificar($solicitud, $codigo, 'DESTINATARIO');
        if ($otp && (int) ($otp->datos['enlace_id'] ?? 0) !== $enlace->id) {
            [$otp, $motivo] = [null, 'INVALIDO'];
        }
        if (! $otp) {
            match ($motivo) {
                'BLOQUEADO' => $this->exigirNoBloqueado($enlace->celular, true),
                'VENCIDO' => $this->error('El código venció. Pedí otro.', 'OTP_VENCIDO'),
                'INCORRECTO' => $this->error('El código no es correcto.', 'OTP_INCORRECTO', 422, ['intentos_restantes' => $quedan]),
                default => $this->error('Ese código ya no sirve. Pedí otro.', 'OTP_INVALIDO'),
            };
        }

        // Asegurado: además, los 3 últimos dígitos del CI del destinatario (si la guía lo tiene).
        $doc = preg_replace('/\D/', '', (string) ($enlace->guia->destinatario['documento'] ?? ''));
        if ($enlace->guia->asegurado && $doc !== '' && substr($doc, -3) !== trim((string) $ci)) {
            $this->error('Los dígitos del CI no coinciden. Pedí otro código e intentá de nuevo.', 'CI_INCORRECTO');
        }

        $hasta = now()->addMinutes(self::VERIFICACION_MIN);
        $enlace->update(['verificado_hasta' => $hasta->format('Y-m-d H:i:s')]);

        return ['verificado' => true, 'verificado_hasta' => $hasta->format('Y-m-d H:i:s')];
    }

    /**
     * DST-04/05/06: registra el cambio. Devuelve el resumen "antes → ahora" (DST-07), el estado y, si
     * hay recargo por pagar, el QR.
     */
    public function cambiar(EnlaceDestinatario $enlace, array $d, string $canal): array
    {
        $g = $enlace->guia;
        $tipo = $d['tipo'];
        if ($tipo !== 'INSTRUCCION' && ($motivo = $this->motivoCambiosCerrados($g))) {
            $this->error($motivo, 'CAMBIOS_CERRADOS');
        }
        $requiereOtp = in_array($tipo, ['DIRECCION', 'RETIRO_SUCURSAL', 'AUTORIZADO'], true);
        if ($requiereOtp && ! $enlace->verificado()) {
            $this->error('Para proteger tu envío, confirmá que sos vos con el código que te mandamos por WhatsApp.', 'VERIFICACION_REQUERIDA', 403);
        }

        $datos = ['tipo' => $tipo, 'verificado_otp' => $requiereOtp];
        $antes = $this->antes($g, $tipo);
        switch ($tipo) {
            case 'FECHA':
                if (! in_array($d['nueva_fecha'], $this->fechasDisponibles($g), true)) {
                    $this->error('Elegí una de las fechas disponibles.', 'FECHA_NO_DISPONIBLE');
                }
                $datos += ['nueva_fecha' => $d['nueva_fecha'], 'nueva_franja' => $d['franja'] ?? null];
                $ahora = ['fecha' => $d['nueva_fecha'], 'franja' => $d['franja'] ?? null];
                break;
            case 'DIRECCION':
                [$direccion, $zona] = $this->nuevaDireccion($g, $d, $enlace->celular);
                $datos += ['nueva_direccion_id' => $direccion->id, 'recargo' => $this->tarifas->recargoPorCambioDeZona($g, $zona->id)];
                $ahora = ['lugar' => trim("{$d['calle']} ".($d['numero'] ?? '')), 'zona' => $zona->nombre];
                break;
            case 'RETIRO_SUCURSAL':
                $suc = $this->sucursalesDeRetiro($g)->firstWhere('id', (int) $d['sucursal_id'])
                    ?? $this->error('Elegí una sucursal de la ciudad de destino. Para enviarlo a otra ciudad llamá a nuestro call center.', 'OTRA_CIUDAD');
                $datos += ['sucursal_retiro_id' => $suc->id];
                $ahora = ['lugar' => "Retiro en {$suc->name}", 'direccion' => $suc->address];
                break;
            case 'AUTORIZADO':
                $datos += ['autorizado_nombre' => $d['nombre'], 'autorizado_doc' => $d['documento'], 'autorizado_relacion' => $d['relacion'],
                    'autorizado_celular' => $d['celular'] ?? null];
                $ahora = ['persona' => $d['nombre'], 'relacion' => $d['relacion']];
                break;
            default:
                $datos += ['instrucciones' => $d['instrucciones'] ?? null, 'audio_url' => $d['audio_url'] ?? null];
                $ahora = ['instrucciones' => $d['instrucciones'] ?? null, 'audio' => ! empty($d['audio_url'])];
        }

        // Un cambio de lugar nuevo reemplaza al que seguía esperando el pago.
        if (in_array($tipo, ['DIRECCION', 'RETIRO_SUCURSAL'], true)) {
            $viejos = SolicitudCambioEntrega::where('guia_id', $g->id)->whereIn('tipo', ['DIRECCION', 'RETIRO_SUCURSAL'])->where('estado', 'PENDIENTE_PAGO')->pluck('id');
            SolicitudCambioEntrega::whereIn('id', $viejos)->update(['estado' => 'VENCIDA']);
            CobroQr::whereIn('solicitud_cambio_id', $viejos)->where('estado', 'ESPERANDO')->update(['estado' => 'ANULADO']);
        }

        $cambio = $this->registrar->handle($g, $datos, $canal);
        $cobro = (float) $cambio->recargo > 0 && ! $cambio->pago_id && $cambio->estado !== 'RECHAZADA' ? $this->cobros->emitirCambio($cambio) : null;

        return [
            ...$this->cambioJson($cambio),
            'antes' => $antes,
            'ahora' => $ahora,
            'mensaje' => match ($cambio->estado) {
                'PENDIENTE_APROBACION' => 'Le pedimos autorización al remitente; te avisaremos.',
                'PENDIENTE_PAGO' => 'Pagá el recargo con el QR para confirmar el cambio.',
                default => 'Listo, te confirmamos también por WhatsApp.',
            },
            'pago' => $cobro ? CobrosQr::json($cobro) : null,
        ];
    }

    /** DST-07: estado del QR del recargo (y lo da por vencido si pasaron los 10 minutos). */
    public function pago(SolicitudCambioEntrega $cambio): array
    {
        $cobro = CobroQr::where('solicitud_cambio_id', $cambio->id)->latest('id')->first();
        $cobro = $cobro ? $this->cobros->actualizar($cobro) : null;

        return ['cambio' => $this->cambioJson($cambio->fresh()), 'pago' => $cobro ? CobrosQr::json($cobro) : null];
    }

    /** DST-07: otro QR (el anterior venció). */
    public function nuevoQr(SolicitudCambioEntrega $cambio): array
    {
        if ($cambio->pago_id || (float) $cambio->recargo <= 0 || in_array($cambio->estado, ['RECHAZADA', 'VENCIDA'], true)) {
            $this->error('Este cambio no tiene un recargo por pagar.', 'SIN_RECARGO');
        }
        $cobro = $this->cobros->emitirCambio($cambio);

        return ['cambio' => $this->cambioJson($cambio), 'pago' => CobrosQr::json($cobro)];
    }

    /** DST-08: una calificación por guía, solo después de la entrega; va al mensajero que la entregó. */
    public function calificar(Guia $g, array $d): array
    {
        if ($g->estado !== 'ENT') {
            $this->error('Vas a poder calificar cuando recibas tu envío.', 'AUN_NO_ENTREGADA');
        }
        if (Calificacion::where('guia_id', $g->id)->where('origen', 'DESTINATARIO')->exists()) {
            $this->error('Ya calificaste esta entrega. ¡Gracias!', 'YA_CALIFICADA', 409);
        }
        $intento = DB::table('intento_entrega')->where('guia_id', $g->id)->where('resultado', 'ENTREGADO')->latest('ocurrido_en')->first(['tarea_id', 'atendido_por']);
        $c = Calificacion::create([
            'guia_id' => $g->id, 'tarea_id' => $intento?->tarea_id, 'user_id' => $intento?->atendido_por, 'estrellas' => $d['estrellas'],
            'etiquetas' => array_values(array_unique($d['etiquetas'] ?? [])) ?: null, 'comentario' => $d['comentario'] ?? null, 'origen' => 'DESTINATARIO',
        ]);

        return [
            'estrellas' => $c->estrellas, 'etiquetas' => $c->etiquetas, 'comentario' => $c->comentario,
            /** Con 1 o 2 estrellas la app ofrece "¿Quieres hacer un reclamo?" (StageWEB, contacto con asunto RECLAMO). */
            'sugerir_reclamo' => $c->estrellas <= 2,
        ];
    }

    /** Fechas a elegir: próximos días hábiles (sin domingos ni feriados de la ciudad de destino), desde mañana o pasado mañana según la hora de corte. */
    public function fechasDisponibles(Guia $g): array
    {
        $s = $g->servicio;
        if ($s && ! $s->permite_cambio_fecha) {
            return [];
        }
        $ahora = now('America/La_Paz');
        $corte = (string) ParametrosEmpresa::valor('operacion', 'hora_corte_autogestion');
        $dia = $ahora->copy()->startOfDay()->addDays($ahora->format('H:i') < $corte ? 1 : 2);
        // El tope de la base: hasta hoy + máximo de días hábiles + 2 (fines de semana).
        $max = $s?->max_dias_reprogramar ?? 5;
        $limite = $ahora->copy()->startOfDay()->addDays($max + 2);

        $calendario = app(Calendario::class);
        $fechas = [];
        while (count($fechas) < min(5, $max) && $dia->lte($limite)) {
            if ($calendario->esHabil($dia, $g->ciudad_destino_id)) {
                $fechas[] = $dia->toDateString();
            }
            $dia->addDay();
        }

        return $fechas;
    }

    private function motivoCambiosCerrados(Guia $g): ?string
    {
        if (in_array($g->estado, self::CERRADOS, true)) {
            return $g->estado === 'RUT' ? 'Tu paquete ya está en camino; habla con tu mensajero.' : 'Este envío ya no admite cambios.';
        }
        if (! $g->permite_cambios_destinatario) {
            return 'El remitente no permite cambios en este envío.';
        }
        // Ya está en la ruta de un mensajero (planificada y publicada): cambiarla desarma la ruta.
        if (DB::table('tarea')->where('guia_id', $g->id)->where('tipo', 'ENTREGA')->whereIn('estado', ['ASIGNADA', 'EN_CAMINO'])->exists()) {
            return 'Tu entrega ya está en la ruta de un mensajero. Podés dejar instrucciones o hablar con tu mensajero.';
        }

        return null;
    }

    /** @return array{0: Direccion, 1: object} */
    private function nuevaDireccion(Guia $g, array $d, string $celular): array
    {
        $zona = DB::table('zona_reparto')->join('branches', 'branches.id', '=', 'zona_reparto.sucursal_id')
            ->whereRaw('zona_reparto.id = fn_zona_de_punto(ST_GeogFromText(?))', [sprintf('POINT(%F %F)', $d['lng'], $d['lat'])])
            ->first(['zona_reparto.id', 'zona_reparto.nombre', 'branches.ciudad_id']);
        if (! $zona) {
            $this->error('Esa dirección está fuera de nuestra zona de reparto.', 'FUERA_DE_COBERTURA');
        }
        if ((int) $zona->ciudad_id !== (int) $g->ciudad_destino_id) {
            $this->error('Para enviarlo a otra ciudad llamá a nuestro call center.', 'OTRA_CIUDAD');
        }

        // La dirección queda en la libreta del remitente, bajo el contacto del destinatario (la base exige
        // que toda dirección sea de un cliente o de un contacto); si la guía no tenía contacto, se crea.
        $contactoId = $g->destinatario['contacto_id'] ?? null;
        if (! $contactoId || ! Contacto::whereKey($contactoId)->exists()) {
            $contactoId = Contacto::create([
                'cliente_id' => $g->cliente_id, 'nombre' => $g->destinatario['nombre'] ?? 'Destinatario',
                'nro_documento' => $g->destinatario['documento'] ?? null, 'celular' => $celular,
            ])->id;
        }
        $direccion = Direccion::create([
            'contacto_id' => $contactoId, 'ciudad_id' => $g->ciudad_destino_id, 'calle' => $d['calle'], 'numero' => $d['numero'] ?? null, 'referencia' => $d['referencia'],
            'zona_barrio' => $d['zona_barrio'] ?? null, 'punto' => [$d['lng'], $d['lat']], 'audio_url' => $d['audio_url'] ?? null, 'celular' => $celular,
        ]);

        return [$direccion, $zona];
    }

    private function sucursalesDeRetiro(Guia $g)
    {
        return Branch::where('activa', true)->where('ciudad_id', $g->ciudad_destino_id)->whereIn('tipo', ['OFICINA', 'AGENCIA', 'HUB'])->orderBy('name')->get();
    }

    private function antes(Guia $g, string $tipo): array
    {
        return match ($tipo) {
            'FECHA' => ['fecha' => $g->fecha_estimada ? Carbon::parse($g->fecha_estimada)->toDateString() : null],
            'DIRECCION', 'RETIRO_SUCURSAL' => ['lugar' => $g->sucursal_retiro_id
                ? 'Retiro en '.Branch::whereKey($g->sucursal_retiro_id)->value('name')
                : ($g->direccion_entrega_id ? DB::table('direccion')->where('id', $g->direccion_entrega_id)->selectRaw("concat_ws(' ', calle, numero) as t")->value('t') : ($g->destinatario['direccion'] ?? null))],
            'AUTORIZADO' => ['persona' => $g->destinatario['nombre'] ?? null],
            default => ['instrucciones' => null],
        };
    }

    private function cambioJson(SolicitudCambioEntrega $c): array
    {
        return [
            'id' => $c->id, 'tipo' => $c->tipo,
            /** APLICADA, PENDIENTE_PAGO (falta pagar el recargo), PENDIENTE_APROBACION (lo autoriza el remitente), RECHAZADA o VENCIDA. */
            'estado' => $c->estado,
            'recargo' => (float) $c->recargo,
            'canal' => $c->canal,
        ];
    }

    private function exigirNoBloqueado(string $celular, bool $recienBloqueado = false): void
    {
        if ($recienBloqueado || $this->codigos->bloqueadoHasta($celular)) {
            $tel = ParametrosEmpresa::valor('datos', 'telefono');
            $this->error('Demasiados intentos. Probá de nuevo en '.CodigoAcceso::BLOQUEO_MIN.' minutos'.($tel ? " o llamá al {$tel}." : '.'), 'OTP_BLOQUEADO', 429);
        }
    }

    private function error(string $mensaje, string $codigo, int $status = 422, array $extra = []): never
    {
        abort(response()->json(['message' => $mensaje, 'codigo' => $codigo, ...$extra], $status));
    }
}
