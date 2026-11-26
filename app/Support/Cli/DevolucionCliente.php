<?php

namespace App\Support\Cli;

use App\Actions\CreateGuiaAction;
use App\Jobs\SendWhatsAppPlantilla;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\ClienteUsuario;
use App\Models\Contacto;
use App\Models\CuentaCorrienteMov;
use App\Models\Guia;
use App\Models\Servicio;
use App\Support\Clientes\CreditoCliente;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * StageCLI · CLI-17 Crear devolución: una guía de retorno desde un envío entregado (ej. la devolución
 * de una compra en línea). Va del que devuelve (el destinatario original) de vuelta al cliente.
 *
 * - Quién paga: el cliente (a crédito si tiene, si no con QR) o el que devuelve (al mensajero en el
 *   recojo).
 * - Piezas: las que se devuelven (todas o algunas de la guía original).
 * - Recojo en la dirección del que devuelve (prellenada con la de entrega; queda en su libreta como
 *   punto de recojo) o lo lleva él a una sucursal.
 * - Destino: una dirección del cliente o una sucursal donde retira.
 * - El mensajero lleva las etiquetas (el que devuelve no tiene por qué tener impresora); el enlace de
 *   seguimiento se le manda por WhatsApp.
 */
class DevolucionCliente
{
    public function __construct(private CreateGuiaAction $guias, private LibretaCliente $libreta) {}

    /** Lo que se puede devolver y los datos para prellenar la pantalla. */
    public function datos(Cliente $cliente, Guia $original): array
    {
        $original->load(['piezas' => fn ($q) => $q->orderBy('nro_pieza'), 'ciudadDestino:id,nombre', 'servicio:id,codigo,nombre']);
        $entrega = $original->direccion_entrega_id
            ? DB::selectOne('select d.*, ST_Y(d.punto::geometry) as lat, ST_X(d.punto::geometry) as lng from direccion d where d.id = ?', [$original->direccion_entrega_id])
            : null;
        $destino = $this->libreta->consulta($cliente)->orderByDesc('predeterminada')->orderBy('id')->first();

        return [
            'puede' => $this->motivoNoPuede($original) === null,
            'motivo' => $this->motivoNoPuede($original),
            'original' => [
                'id' => $original->id, 'numero' => $original->numero, 'servicio' => $original->servicio?->nombre,
                'destinatario' => $original->destinatario['nombre'] ?? null, 'destino' => $original->ciudadDestino?->nombre,
                'entregada_en' => $original->entregada_en ? substr((string) $original->getRawOriginal('entregada_en'), 0, 16) : null,
            ],
            'piezas' => $original->piezas->map(fn ($p) => [
                'codigo' => $p->codigo, 'tipo_embalaje' => $p->tipo_embalaje, 'peso_kg' => (float) $p->peso_kg, 'descripcion' => $p->descripcion,
            ])->values(),
            /** Prellenado: el que devuelve y su dirección (la de entrega original). */
            'devuelve' => [
                'nombre' => $original->destinatario['nombre'] ?? null, 'celular' => $original->destinatario['telefono'] ?? null,
                'direccion' => $entrega ? [
                    'ciudad_id' => $entrega->ciudad_id, 'calle' => $entrega->calle, 'numero' => $entrega->numero, 'zona_barrio' => $entrega->zona_barrio,
                    'referencia' => $entrega->referencia, 'lat' => (float) $entrega->lat, 'lng' => (float) $entrega->lng,
                ] : null,
            ],
            'destino_sugerido' => $destino ? ['direccion_id' => $destino->id, 'alias' => $destino->alias] : null,
            'servicio_id' => $original->servicio_id,
        ];
    }

    public function motivoNoPuede(Guia $original): ?string
    {
        return match (true) {
            $original->es_retorno => 'Es una guía de retorno.',
            $original->estado !== 'ENT' => 'Solo se crea una devolución de un envío entregado.',
            Guia::where('guia_original_id', $original->id)->where('es_retorno', true)->where('estado', '<>', 'ANU')->exists() => 'Este envío ya tiene una devolución.',
            default => null,
        };
    }

    /** Crea la guía de retorno (y su recojo). */
    public function crear(Cliente $cliente, ClienteUsuario $usuario, Guia $original, array $d): Guia
    {
        if ($motivo = $this->motivoNoPuede($original)) {
            throw ValidationException::withMessages(['guia' => $motivo]);
        }
        $servicio = Servicio::paraCliente($cliente)->find($d['servicio_id'] ?? $original->servicio_id)
            ?? throw ValidationException::withMessages(['servicio_id' => 'Ese servicio no está disponible para tu cuenta.']);
        $piezas = $original->piezas()->orderBy('nro_pieza')->get();
        $elegidas = isset($d['piezas']) ? $piezas->whereIn('codigo', $d['piezas'])->values() : $piezas;
        if ($elegidas->isEmpty() || (isset($d['piezas']) && $elegidas->count() !== count(array_unique($d['piezas'])))) {
            throw ValidationException::withMessages(['piezas' => 'Elegí las piezas de esta guía que se devuelven.']);
        }

        // Quién paga.
        $pagaCliente = ($d['paga'] ?? 'REMITENTE') === 'REMITENTE';
        $credito = $pagaCliente && $cliente->modalidad_pago === 'CREDITO' && $usuario->puede_credito;
        $medio = $pagaCliente ? ($credito ? 'CREDITO' : 'QR') : 'MENSAJERO';

        // Destino: dirección del cliente o sucursal donde retira.
        if (! empty($d['destino']['sucursal_id'])) {
            $retiro = Branch::where('activa', true)->find($d['destino']['sucursal_id']) ?? throw ValidationException::withMessages(['destino.sucursal_id' => 'Esa sucursal no está disponible.']);
            $ciudadDestino = (int) $retiro->ciudad_id;
            $dirDestino = null;
            $textoDestino = "Retira en sucursal {$retiro->name}";
        } else {
            $dirDestino = $this->libreta->consulta($cliente)->find($d['destino']['direccion_id'] ?? 0)
                ?? throw ValidationException::withMessages(['destino.direccion_id' => 'Elegí una de tus direcciones.']);
            $retiro = null;
            $ciudadDestino = (int) $dirDestino->ciudad_id;
            $textoDestino = trim($dirDestino->calle.' '.$dirDestino->numero);
        }

        return DB::transaction(function () use ($cliente, $usuario, $original, $d, $servicio, $elegidas, $medio, $credito, $retiro, $dirDestino, $ciudadDestino, $textoDestino) {
            $devuelve = $d['devuelve'];
            $recojo = ($d['recojo']['modo'] ?? 'DIRECCION') === 'DIRECCION';
            $dirRecojo = null;
            if ($recojo) {
                // El que devuelve queda en la libreta (o se usa su contacto) con su dirección como punto de recojo.
                $contacto = $original->contacto_destino_id ? Contacto::where('cliente_id', $cliente->id)->find($original->contacto_destino_id) : null;
                $contacto ??= Contacto::create(['cliente_id' => $cliente->id, 'cliente_usuario_id' => $usuario->id, 'nombre' => $devuelve['nombre'], 'celular' => $devuelve['celular']]);
                $dirRecojo = $this->libreta->guardar($cliente, $usuario, $devuelve['direccion'], contacto: $contacto);
                $dirRecojo->forceFill(['sirve_recojo' => true])->save(); // punto de recojo de esta devolución
                $ciudadOrigen = (int) $dirRecojo->ciudad_id;
                $sucursalOrigen = Branch::where('ciudad_id', $ciudadOrigen)->where('activa', true)->orderBy('id')->first();
            } else {
                $sucursalOrigen = Branch::where('activa', true)->find($d['recojo']['sucursal_id'] ?? 0)
                    ?? throw ValidationException::withMessages(['recojo.sucursal_id' => 'Elegí la sucursal donde lo deja.']);
                $ciudadOrigen = (int) $sucursalOrigen->ciudad_id;
            }

            try {
                $guia = $this->guias->handle([
                    'canal' => 'WEB', 'cliente_id' => $cliente->id, 'cliente_usuario_id' => $usuario->id,
                    'branch_id' => $sucursalOrigen?->id, 'servicio_id' => $servicio->id,
                    'sender_name' => $devuelve['nombre'], 'sender_phone' => $devuelve['celular'],
                    'sender_address' => $dirRecojo ? trim($dirRecojo->calle.' '.$dirRecojo->numero) : "Lo deja en sucursal {$sucursalOrigen->name}",
                    'recipient_name' => $cliente->razon_social ?: $cliente->nombre, 'recipient_phone' => $usuario->celular ?: (string) $cliente->celular,
                    'recipient_address' => $textoDestino,
                    'direccion_entrega_id' => $dirDestino?->id,
                    'sucursal_retiro_id' => $retiro?->id,
                    'origin_city' => Ciudad::whereKey($ciudadOrigen)->value('nombre'),
                    'destination_city' => Ciudad::whereKey($ciudadDestino)->value('nombre'),
                    'piezas' => $elegidas->map(fn ($p) => array_filter([
                        'peso_kg' => $p->peso_kg, 'largo_cm' => $p->largo_cm, 'ancho_cm' => $p->ancho_cm, 'alto_cm' => $p->alto_cm,
                        'tipo_embalaje' => $p->tipo_embalaje, 'descripcion' => 'Devolución de '.$p->codigo,
                    ], fn ($v) => $v !== null))->all(),
                    'modalidad_pago' => $credito ? 'CREDITO' : 'PREPAGO',
                    'direccion_recojo_id' => $dirRecojo?->id,
                    'recojo_ventana_desde' => $recojo ? "{$d['recojo']['fecha']} {$d['recojo']['desde']}:00" : null,
                    'recojo_ventana_hasta' => $recojo ? "{$d['recojo']['fecha']} {$d['recojo']['hasta']}:00" : null,
                    'medio_pago_previsto' => $recojo || $medio !== 'MENSAJERO' ? $medio : 'SUCURSAL',
                    'imprime_mensajero' => true,
                    'nota_recojo' => $d['recojo']['nota'] ?? null,
                    'descripcion' => "Devolución de la guía {$original->numero}".(! empty($d['motivo']) ? ": {$d['motivo']}" : ''),
                    'permite_cambios_destinatario' => false,
                    'guia_original_id' => $original->id,
                    'es_retorno' => true,
                ]);
            } catch (QueryException $e) {
                if (str_contains($e->getMessage(), 'P0001') && preg_match('/ERROR:\s+(.+?)(\n|CONTEXT|\(SQL)/s', $e->getMessage(), $m)) {
                    throw ValidationException::withMessages(['recojo' => trim($m[1])]);
                }
                throw $e;
            }

            if ((float) $guia->importe_flete <= 0) {
                throw ValidationException::withMessages(['servicio_id' => "El servicio {$servicio->nombre} no hace la ruta de vuelta."]);
            }
            if ($credito) {
                CreditoCliente::exigir($cliente, (float) $guia->importe_total, 'paga');
                CuentaCorrienteMov::create([
                    'cliente_id' => $cliente->id, 'tipo' => 'CARGO', 'guia_id' => $guia->id, 'importe' => $guia->importe_total,
                    'vence_en' => now()->addDays((int) $cliente->dias_credito)->toDateString(),
                    'descripcion' => "Guía {$guia->numero} (devolución de {$original->numero})", 'fecha' => now(),
                ]);
            }

            return $guia;
        });
    }

    /** "Enviar enlace al cliente por WhatsApp": al que devuelve, con el seguimiento de la devolución. */
    public function enviarEnlace(Guia $retorno): string
    {
        $celular = $retorno->remitente['telefono'] ?? null;
        if (! $celular) {
            throw ValidationException::withMessages(['guia' => 'La devolución no tiene el celular de quien devuelve.']);
        }
        $enlace = url('/?guia='.urlencode((string) $retorno->numero));
        SendWhatsAppPlantilla::dispatch($celular, 'plantilla_devolucion_enlace', [
            (string) ($retorno->remitente['nombre'] ?? ''), (string) (tenant('name') ?? config('app.name')), (string) $retorno->numero, $enlace,
        ]);

        return $enlace;
    }
}
