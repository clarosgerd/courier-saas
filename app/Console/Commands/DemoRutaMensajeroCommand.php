<?php

namespace App\Console\Commands;

use App\Actions\CreateGuiaAction;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Direccion;
use App\Models\Pieza;
use App\Models\Ruta;
use App\Models\Servicio;
use App\Models\SolicitudRecojo;
use App\Models\Tarea;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Jornadas\ResuelveJornadaDelDia;
use App\Support\Log\RecojosLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Datos para probar la app del mensajero (NexsolCargo Messenger) de punta a punta: una ruta publicada
 * para hoy con 5 entregas en Santa Cruz (una contra entrega, una por cobrar y una con dos piezas), un
 * recojo con dos pre-guías y otro en la bolsa (guía asistida). El
 * mensajero inicia la jornada en la app, carga el vehículo (MSG-05), sale a ruta y entrega.
 *
 * Correr después de `demo:preparar`. Imprime los códigos de las piezas para escanearlos o tipearlos.
 */
class DemoRutaMensajeroCommand extends Command
{
    protected $signature = 'demo:ruta-mensajero {tenant=empresa-demo : Empresa}
        {--email= : Mensajero (por defecto juan@ de la empresa)}
        {--nueva : Crea otra ruta aunque ya haya una hoy (la anterior queda cerrada)}';

    protected $description = 'Arma una ruta de hoy con entregas para probar la app del mensajero';

    /** Paradas cerca de Equipetrol (Santa Cruz): nombre, dirección, lat, lng, extra de la guía, piezas. */
    private const PARADAS = [
        ['María Fernández', 'Calle Los Claveles 245, Equipetrol', -17.7627, -63.1972, ['payment_type' => 'cod', 'cod_amount' => 150], 2],
        ['Carlos Rojas', 'Av. San Martín 820, Equipetrol', -17.7651, -63.1958, ['modalidad_pago' => 'COLLECT'], 1],
        ['Ferretería El Tornillo', 'Calle 7 Este 33, Barrio Urbarí', -17.7712, -63.1921, [], 1],
        ['Lucía Vaca', 'Av. Beni 1450, 3er anillo', -17.7598, -63.1834, [], 1],
        ['Oficina Andina SRL', 'Calle Ibáñez 12, Centro', -17.7836, -63.1812, [], 1],
    ];

    public function handle(ResuelveJornadaDelDia $jornadas): int
    {
        $tenant = Tenant::find($this->argument('tenant'));
        if (! $tenant) {
            $this->error("No existe la empresa '{$this->argument('tenant')}'.");

            return self::FAILURE;
        }
        tenancy()->initialize($tenant);

        $email = $this->option('email') ?: 'juan@'.str_replace('.courier-saas.test', '.test', (string) $tenant->domains()->value('domain'));
        $u = User::where('email', $email)->first();
        $sucursal = $u?->sucursales()->value('branches.id');
        if (! $u || ! $sucursal) {
            $this->error("No existe el mensajero {$email} con una sucursal (correr antes demo:preparar).");

            return self::FAILURE;
        }

        $jornada = $jornadas->paraCourier($u->id, $sucursal);
        $hoy = ResuelveJornadaDelDia::hoy();
        $existente = Ruta::where('user_id', $u->id)->whereDate('fecha', $hoy)->where('estado', '<>', 'CERRADA')->first();
        if ($existente && ! $this->option('nueva')) {
            $this->warn("{$u->name} ya tiene la ruta #{$existente->id} hoy (con --nueva se arma otra).");

            return self::SUCCESS;
        }
        $existente?->update(['estado' => 'CERRADA']);

        [$piezas, $recojos] = DB::transaction(function () use ($u, $sucursal, $jornada, $hoy) {
            $ruta = Ruta::create(['jornada_id' => $jornada->id, 'user_id' => $u->id, 'sucursal_id' => $sucursal, 'fecha' => $hoy, 'publicada_en' => now()->format('Y-m-d H:i:s')]);
            $cliente = Cliente::firstOrCreate(['nombre' => 'Tienda Kantuta (demo)'], ['tipo_persona' => 'NATURAL', 'canal_alta' => 'ADMIN', 'nro_documento' => '7654321']);
            $codigos = [];
            foreach (self::PARADAS as $i => [$nombre, $direccion, $lat, $lng, $extra, $n]) {
                $g = app(CreateGuiaAction::class)->handle([
                    'canal' => 'MOSTRADOR', 'cliente_id' => $cliente->id, 'branch_id' => $sucursal,
                    'sender_name' => 'Tienda Kantuta', 'sender_phone' => '70000000', 'sender_address' => 'Av. Cañoto 100',
                    'recipient_name' => $nombre, 'recipient_phone' => '7'.str_pad((string) (1000000 + $i * 1111), 7, '0', STR_PAD_LEFT), 'recipient_address' => $direccion,
                    'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz', 'piezas' => array_fill(0, $n, ['peso_kg' => 1.5]),
                ] + $extra);
                if (($extra['modalidad_pago'] ?? null) === 'COLLECT') {
                    DB::table('guia')->where('id', $g->id)->update(['importe_total' => 85]);
                }
                Tarea::create(['tipo' => 'ENTREGA', 'guia_id' => $g->id, 'ruta_id' => $ruta->id, 'orden' => $i + 1, 'user_id' => $u->id,
                    'estado' => 'ASIGNADA', 'punto' => [$lng, $lat]]);
                foreach (Pieza::where('guia_id', $g->id)->orderBy('nro_pieza')->pluck('codigo') as $codigo) {
                    $codigos[] = [$i + 1, $nombre, $g->numero, $codigo];
                }
            }

            return [$codigos, $this->recojos($u, $sucursal, $hoy, $cliente)];
        });

        $this->info("Ruta de hoy ({$hoy}) para {$u->name}: ".count(self::PARADAS).' entregas.');
        $this->table(['Parada', 'Destinatario', 'Guía', 'Pieza (código para escanear)'], $piezas);
        $this->table(['Recojo', 'Guía', 'Pieza'], $recojos);
        $this->line('En la app: iniciar jornada → Cargar vehículo (escanear o "Recibir todo") → Salir a ruta → entregar y recoger.');

        return self::SUCCESS;
    }

    /**
     * Fase 3: un recojo asignado (dos pre-guías: una al contado para cobrar y una a crédito) y uno
     * publicado en la bolsa con el chip "Guía asistida".
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private function recojos(User $u, int $sucursal, string $hoy, Cliente $cliente): array
    {
        $ciudad = Ciudad::where('nombre', 'Santa Cruz')->value('id');
        $solicitud = function (string $calle, float $lat, float $lng, string $desde, string $hasta, array $extra = []) use ($cliente, $ciudad, $sucursal, $hoy) {
            $d = Direccion::create(['cliente_id' => $cliente->id, 'ciudad_id' => $ciudad, 'calle' => $calle, 'numero' => '', 'zona_barrio' => 'Equipetrol', 'punto' => [$lng, $lat]]);

            return SolicitudRecojo::create(['cliente_id' => $cliente->id, 'direccion_id' => $d->id, 'sucursal_id' => $sucursal,
                'ventana_desde' => "{$hoy} {$desde}:00", 'ventana_hasta' => "{$hoy} {$hasta}:00", 'piezas_estimadas' => 2] + $extra);
        };
        $filas = [];

        $s = $solicitud('Av. Las Ramblas 45', -17.7668, -63.1990, '15:00', '17:00');
        $tarea = app(RecojosLog::class)->asignar($s, $u, $u);
        foreach ([['Pedro Suárez', 'PREPAGO', 'MENSAJERO'], ['Distribuidora Sur', 'CREDITO', 'CREDITO']] as [$nombre, $modalidad, $medio]) {
            $g = app(CreateGuiaAction::class)->handle(['canal' => 'WEB', 'cliente_id' => $cliente->id, 'branch_id' => $sucursal, 'servicio_id' => Servicio::where('activo', true)->value('id'),
                'sender_name' => 'Tienda Kantuta', 'sender_phone' => '70000000', 'sender_address' => 'Av. Las Ramblas 45',
                'recipient_name' => $nombre, 'recipient_phone' => '71234567', 'recipient_address' => 'Calle Junín 300',
                'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz', 'modalidad_pago' => $modalidad, 'piezas' => [['peso_kg' => 2]]]);
            DB::table('guia')->where('id', $g->id)->update(['estado' => 'RAS', 'medio_pago_previsto' => $medio]);
            DB::table('pieza')->where('guia_id', $g->id)->update(['estado' => 'RAS']);
            DB::table('solicitud_recojo_guia')->insert(['solicitud_id' => $s->id, 'guia_id' => $g->id]);
            $filas[] = ["Recojo (tarea {$tarea->id})", "{$nombre} · {$modalidad}", Pieza::where('guia_id', $g->id)->value('codigo')];
        }

        $b = $solicitud('Calle Libertad 210', -17.7790, -63.1850, '16:00', '18:00', ['guia_asistida' => true]);
        $filas[] = ["Bolsa (recojo {$b->id})", 'Guía asistida', '—'];

        return $filas;
    }
}
