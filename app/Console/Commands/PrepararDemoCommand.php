<?php

namespace App\Console\Commands;

use App\Actions\CrearEmpresaAction;
use App\Actions\CreateGuiaAction;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Dispositivo;
use App\Models\Guia;
use App\Models\Itinerario;
use App\Models\RangoNumeracion;
use App\Models\Servicio;
use App\Models\Tenant;
use App\Models\Transportista;
use App\Models\User;
use App\Models\VehiculoAsignacion;
use App\Support\Etiquetas\Activos;
use App\Support\Numeracion\Talonarios;
use App\Support\Pagos\Cupones;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Datos de ejemplo para la demo de los cambios v2 (sección 14 de la especificación): sucursales y
 * hubs (Sucre en modo simplificado, agencia Potosí), personal con sus celulares, flota, zonas, almacén,
 * tarifas, red de tramos, clientes, cupones, talonario, impresora y unas guías de partida para los
 * flujos (observación y división, despacho del día de Sucre).
 *
 * Idempotente: se puede correr de nuevo sin duplicar (busca por códigos y correos). No borra nada.
 * Contraseña de todos los usuarios de la demo: `password`.
 */
class PrepararDemoCommand extends Command
{
    protected $signature = 'demo:preparar {tenant=empresa-demo : Empresa donde cargar los datos}
        {--nuevas-guias : Crea otro juego de guías de partida (para repetir la demo después de un ensayo)}
        {--crear : Si la empresa no existe, la da de alta (base propia, subdominio y admin@{empresa}.test con contraseña "password")}';

    protected $description = 'Carga (o completa) los datos de ejemplo de la demo v2 en una empresa';

    public function handle(): int
    {
        $tenant = Tenant::find($this->argument('tenant'));
        if (! $tenant && $this->option('crear')) {
            $tenant = $this->crearEmpresa((string) $this->argument('tenant'));
        }
        if (! $tenant) {
            $this->error("No existe la empresa '{$this->argument('tenant')}' (con --crear se da de alta).");

            return self::FAILURE;
        }
        tenancy()->initialize($tenant);
        $dominio = $tenant->domains()->value('domain');

        $admin = User::where('role', 'admin')->orderBy('id')->firstOrFail();
        $ciudad = fn (string $c) => Ciudad::where('codigo', $c)->value('id');

        // ---- Sucursales y hubs ------------------------------------------------------------------
        $suc = fn (string $abr, string $nombre, string $tipo, string $cod, string $dir, array $extra = []) => Branch::updateOrCreate(['abreviatura' => $abr],
            ['name' => $nombre, 'tipo' => $tipo, 'ciudad_id' => $ciudad($cod), 'city' => Ciudad::where('codigo', $cod)->value('nombre'), 'address' => $dir, 'activa' => true] + $extra);
        $lpz = $suc('LPZ', 'La Paz Central', 'OFICINA', 'LPB', 'Av. Arce 2450, Sopocachi');
        $eal = $suc('EAL', 'El Alto', 'OFICINA', 'LPB', 'Av. 6 de Marzo 1200, El Alto');
        $cbb = $suc('CBB', 'Hub Cochabamba', 'HUB', 'CBB', 'Av. Ayacucho 450', ['es_hub_transito' => true]);
        $scz = $suc('SCZ', 'Santa Cruz Equipetrol', 'OFICINA', 'VVI', 'Av. San Martín 600, Equipetrol');
        $scn = $suc('SCN', 'Hub Santa Cruz Norte', 'HUB', 'VVI', 'Av. Banzer km 6', ['es_hub_transito' => true]);
        $sre = $suc('SRE', 'Sucre', 'OFICINA', 'SRE', 'Calle Junín 120', ['modo_operacion' => 'SIMPLIFICADO']);
        $pti = $suc('PTI', 'Agencia Potosí', 'AGENCIA', 'POI', 'Calle Bolívar 33');

        // ---- Personal (contraseña "password") ---------------------------------------------------
        $usuario = function (string $email, string $nombre, string $rol, array $sucursales) {
            $u = User::where('email', $email)->first() ?? new User(['email' => $email, 'password' => 'password']);
            $u->fill(['name' => $nombre, 'role' => $rol])->forceFill(['is_active' => true])->save();
            $u->sucursales()->sync($sucursales);

            return $u;
        };
        $juan = $usuario("juan@{$this->correo()}", 'Juan Mamani', 'mensajero', [$scz->id]);
        $luis = $usuario("luis@{$this->correo()}", 'Luis Choque', 'mensajero', [$lpz->id]);
        $usuario("patricia@{$this->correo()}", 'Patricia Gutiérrez', 'operador', [$scz->id]);
        $usuario("diego@{$this->correo()}", 'Diego Arce', 'cajero', [$lpz->id]);
        $usuario("despachador@{$this->correo()}", 'Despacho La Paz', 'despachador', [$lpz->id]);
        $maria = $usuario("maria@{$this->correo()}", 'María Choque', 'agente_movil', [$sre->id]);

        // Celulares aprobados (header X-Dispositivo) y la banda de María para numerar sin conexión.
        $celular = fn (User $u, string $id) => Dispositivo::updateOrCreate(['identificador' => $id],
            ['user_id' => $u->id, 'modelo' => 'Galaxy A15', 'plataforma' => 'ANDROID', 'estado' => 'ACTIVO', 'registrado_en' => now(), 'aprobado_por' => $admin->id, 'aprobado_en' => now()]);
        $celular($juan, 'CEL-JUAN');
        $celular($luis, 'CEL-LUIS');
        $celMaria = $celular($maria, 'CEL-MARIA');
        RangoNumeracion::firstOrCreate(['tipo' => 'GUIA', 'dispositivo_id' => $celMaria->id],
            ['desde' => 90000, 'hasta' => 90099, 'siguiente' => 90000, 'activo' => true, 'talonario' => false]);

        // ---- Flota, zonas y almacén ---------------------------------------------------------------
        DB::table('vehiculo')->updateOrInsert(['placa' => '2345-KLM'], ['sucursal_id' => $scz->id, 'tipo_transporte' => 'MOTO', 'descripcion' => 'Moto de Juan Mamani',
            'capacidad_kg' => 40, 'capacidad_m3' => 0.12, 'es_propio' => true, 'activo' => true]);
        DB::table('vehiculo')->updateOrInsert(['placa' => '3456-PQR'], ['sucursal_id' => $lpz->id, 'tipo_transporte' => 'FURGON', 'descripcion' => 'Furgón de Luis Choque',
            'capacidad_kg' => 800, 'capacidad_m3' => 4.5, 'es_propio' => true, 'activo' => true]);
        foreach (['2345-KLM' => $juan, '3456-PQR' => $luis] as $placa => $m) {
            $vid = DB::table('vehiculo')->where('placa', $placa)->value('id');
            if (! VehiculoAsignacion::where('vehiculo_id', $vid)->where('user_id', $m->id)->vigente()->exists()) {
                VehiculoAsignacion::create(['vehiculo_id' => $vid, 'user_id' => $m->id, 'desde' => '2026-01-01', 'asignado_por' => $admin->id]);
            }
        }
        $zona = fn (Branch $s, string $cod, string $nombre, string $poligono) => DB::table('zona_reparto')->where('codigo', $cod)->exists() ?: DB::table('zona_reparto')->insert([
            'sucursal_id' => $s->id, 'codigo' => $cod, 'nombre' => $nombre, 'es_extendida' => false, 'activa' => true,
            'area' => DB::raw("ST_Multi(ST_GeomFromText('POLYGON(({$poligono}))', 4326))::geography")]);
        $zona($scz, 'Z07', 'Equipetrol', '-63.20 -17.78, -63.18 -17.78, -63.18 -17.76, -63.20 -17.76, -63.20 -17.78');
        $zona($lpz, 'Z03', 'Centro', '-68.15 -16.51, -68.12 -16.51, -68.12 -16.49, -68.15 -16.49, -68.15 -16.51');
        $almacen = DB::table('almacen')->where('sucursal_id', $lpz->id)->where('nombre', 'Almacén central LPZ')->value('id')
            ?? DB::table('almacen')->insertGetId(['sucursal_id' => $lpz->id, 'nombre' => 'Almacén central LPZ', 'tipo' => 'GENERAL', 'activo' => true]);
        DB::table('zona_almacen')->updateOrInsert(['almacen_id' => $almacen, 'codigo' => 'A'], ['nombre' => 'Zona A', 'tipo' => 'GENERAL', 'activa' => true]);
        $zonaA = DB::table('zona_almacen')->where('almacen_id', $almacen)->where('codigo', 'A')->value('id');
        foreach (range(1, 10) as $r) {
            foreach (range(1, 4) as $n) {
                DB::table('ubicacion_almacen')->updateOrInsert(['almacen_id' => $almacen, 'codigo' => sprintf('A-%02d-%d', $r, $n)],
                    ['zona_id' => $zonaA, 'tipo' => 'ESTANTE', 'activa' => true]);
            }
        }

        // ---- Servicio y tarifas ------------------------------------------------------------------
        $std = Servicio::updateOrCreate(['codigo' => 'STD'], ['nombre' => 'Estándar', 'ambito' => 'NACIONAL', 'factor_volumetrico' => 5000, 'horas_compromiso' => 48,
            'max_dias_reprogramar' => 5, 'admite_seguro' => true, 'visible_cliente' => true, 'activo' => true]);
        $tarifario = DB::table('tarifario')->where('servicio_id', $std->id)->where('nombre', 'Demo nacional')->value('id')
            ?? DB::table('tarifario')->insertGetId(['nombre' => 'Demo nacional', 'servicio_id' => $std->id, 'metodo' => 'MATRIZ', 'vigente_desde' => '2026-01-01']);
        $ciudades = ['LPB', 'VVI', 'CBB', 'SRE', 'POI'];
        foreach ($ciudades as $o) {
            foreach ($ciudades as $d) {
                DB::table('tarifa_rango')->updateOrInsert(['tarifario_id' => $tarifario, 'ciudad_origen_id' => $ciudad($o), 'ciudad_destino_id' => $ciudad($d), 'peso_desde' => 0],
                    ['importe_base' => $o === $d ? 15 : 30, 'importe_kg_adicional' => $o === $d ? 2 : 5]);
            }
        }

        // ---- Red de tramos (bus) -----------------------------------------------------------------
        $bus = Transportista::firstOrCreate(['abreviatura' => 'TCO'], ['nombre' => 'Trans Copacabana', 'tipo_transporte' => 'BUS', 'activo' => true]);
        foreach ([[$sre, $lpz, '20:00', '18:30', 600], [$lpz, $cbb, '08:00', '07:00', 420], [$cbb, $scz, '18:00', '16:30', 480], [$scz, $lpz, '19:00', '17:30', 900]] as [$o, $d, $sal, $corte, $min]) {
            Itinerario::updateOrCreate(['transportista_id' => $bus->id, 'sucursal_origen_id' => $o->id, 'sucursal_destino_id' => $d->id],
                ['dias_semana' => [1, 2, 3, 4, 5, 6, 7], 'hora_salida' => $sal, 'hora_corte' => $corte, 'minutos_transito' => $min, 'vigente_desde' => '2026-01-01', 'activo' => true, 'costo' => 300]);
        }

        // ---- Clientes ----------------------------------------------------------------------------
        $kantuta = Cliente::updateOrCreate(['nit' => '1023456027'], ['tipo_persona' => 'CORPORATIVO', 'nombre' => 'Tienda Kantuta SRL', 'razon_social' => 'Tienda Kantuta SRL',
            'celular' => '71234521', 'email' => 'carla.rojas@kantuta.test', 'estado' => 'ACTIVO', 'canal_alta' => 'ADMIN', 'sucursal_id' => $lpz->id,
            'modalidad_pago' => 'CREDITO', 'limite_credito' => 20000, 'dias_credito' => 30]);
        $marco = Cliente::updateOrCreate(['nro_documento' => '6543210', 'tipo_persona' => 'NATURAL'], ['nombre' => 'Marco Quispe', 'tipo_documento_codigo' => 'CI',
            'celular' => '71234567', 'estado' => 'ACTIVO', 'canal_alta' => 'ADMIN', 'sucursal_id' => $lpz->id]);
        foreach ([$kantuta, $marco] as $c) {
            $c->update(['codigo' => $c->codigo ?? 'CLI-'.str_pad((string) $c->id, 6, '0', STR_PAD_LEFT)]);
        }

        // ---- Cupones, talonario, agencia e impresora ----------------------------------------------
        $cupones = app(Cupones::class);
        if (! DB::table('cupon')->where('codigo', 'PREPAGO-100')->exists()) {
            $cupones->crear(['codigo' => 'PREPAGO-100', 'tipo' => 'SALDO', 'valor' => 100, 'modo_facturacion' => 'VENTA', 'precio_venta' => 100, 'vigente_desde' => '2026-01-01'], $admin);
        }
        if (! DB::table('cupon')->where('codigo', 'BIENVENIDA10')->exists()) {
            $cupones->crear(['codigo' => 'BIENVENIDA10', 'tipo' => 'DESCUENTO', 'porcentaje' => 10, 'modo_facturacion' => 'DESCUENTO', 'vigente_desde' => '2026-01-01'], $admin);
        }
        if (! DB::table('cupon')->where('codigo', 'like', 'NAV26-%')->exists()) {
            $cupones->emitirLote(['tipo' => 'ENVIO', 'envios_incluidos' => 1, 'modo_facturacion' => 'VENTA', 'precio_venta' => 30, 'vigente_desde' => '2026-12-01',
                'vigente_hasta' => '2027-01-15', 'descripcion' => 'Lote navideño'], 50, 'NAV26-', $admin);
        }
        if (! RangoNumeracion::where('talonario', true)->where('desde', 500)->exists()) {
            app(Talonarios::class)->crear(['sucursal_id' => $sre->id, 'desde' => 500, 'cantidad' => 50, 'entregado_a' => 'María Choque (Sucre)'], $admin);
        }
        if (! DB::table('comision_agencia')->where('sucursal_id', $pti->id)->exists()) {
            app(Talonarios::class)->nuevaComision($pti->id, ['porcentaje' => 10, 'vigente_desde' => '2026-12-01'], $admin);
        }
        if (! DB::table('activo')->where('serie', 'XXZQ220-00123')->exists()) {
            $activos = app(Activos::class);
            $zebra = $activos->crear(['tipo' => 'IMPRESORA', 'marca' => 'Zebra', 'modelo' => 'ZQ220', 'serie' => 'XXZQ220-00123', 'sucursal_id' => $scz->id], $admin);
            $activos->asignar($zebra->id, $juan->id, 'Kit del mensajero', $admin);
        }

        // ---- Guías de partida (con --nuevas-guias, otro juego con su propia marca) ------------------
        $tanda = $this->option('nuevas-guias') ? ' '.now()->format('dmHi') : '';
        $guia = fn (Branch $origen, string $destino, Cliente $c, array $piezas, string $marca, array $extra = []) => Guia::where('descripcion', $marca)->exists() ? null
            : app(CreateGuiaAction::class)->handle([...$extra, 'canal' => 'MOSTRADOR', 'cliente_id' => $c->id, 'branch_id' => $origen->id, 'servicio_id' => $std->id,
                'sender_name' => $c->nombre, 'sender_phone' => $c->celular, 'sender_address' => $origen->address, 'recipient_name' => 'Ana Flores',
                'recipient_phone' => '76543298', 'recipient_address' => 'Calle Los Pinos 245, Equipetrol (Edificio Torre Sol, puerta de vidrio)',
                'origin_city' => $origen->city, 'destination_city' => $destino, 'modalidad_pago' => $c->modalidad_pago === 'CREDITO' ? 'CREDITO' : 'PREPAGO', 'piezas' => $piezas,
                'descripcion' => $marca]);
        // Para observar y dividir: una caja aérea con baterías dentro.
        $guia($lpz, 'Santa Cruz', $kantuta, [['peso_kg' => 0.4, 'tipo_envio' => 'SOBRE', 'descripcion' => 'Documentos'],
            ['peso_kg' => 2, 'tipo_envio' => 'CAJA_AEREA', 'descripcion' => 'Ropa'], ['peso_kg' => 3, 'tipo_envio' => 'CAJA_AEREA', 'descripcion' => 'Linterna con baterías']], "DEMO observación y división{$tanda}");
        // Para el despacho del día de Sucre (modo simplificado).
        foreach (['DEMO Sucre 1', 'DEMO Sucre 2', 'DEMO Sucre 3'] as $i => $marca) {
            $guia($sre, 'La Paz', $marco, [['peso_kg' => 1 + $i, 'tipo_envio' => 'CAJA_TERRESTRE']], $marca.$tanda);
        }

        $this->info("Demo lista en {$dominio}.");
        $this->table(['Usuario', 'Rol', 'Sucursal', 'Celular (X-Dispositivo)'], [
            ['admin (el existente)', 'admin', 'todas', '-'],
            ["despachador@{$this->correo()}", 'despachador', 'LPZ', '-'],
            ["diego@{$this->correo()}", 'cajero', 'LPZ', '-'],
            ["patricia@{$this->correo()}", 'operador', 'SCZ', '-'],
            ["juan@{$this->correo()}", 'mensajero', 'SCZ', 'CEL-JUAN'],
            ["luis@{$this->correo()}", 'mensajero', 'LPZ', 'CEL-LUIS'],
            ["maria@{$this->correo()}", 'agente_movil', 'SRE (simplificada)', 'CEL-MARIA (banda 90000-90099)'],
        ]);
        $this->line('Contraseña de los usuarios nuevos: password. Talonario 500-549 (Sucre), cupones PREPAGO-100, BIENVENIDA10 y NAV26-0001..0050.');
        $this->line('Guías de partida: '.Guia::where('descripcion', 'like', 'DEMO %')->where('estado', 'REC')->orderByDesc('numero')->limit(8)->get(['numero', 'descripcion'])
            ->map(fn ($g) => "{$g->numero} ({$g->descripcion})")->implode(', '));

        return self::SUCCESS;
    }

    /** Alta de la empresa (como desde StageBACK): base propia migrada, subdominio y su admin. */
    private function crearEmpresa(string $slug): Tenant
    {
        $r = app(CrearEmpresaAction::class)->handle(['name' => 'Stage Courier Bolivia', 'slug' => $slug,
            'admin_nombre' => 'Administrador', 'admin_email' => "admin@{$slug}.test", 'status' => 'active']);
        $r['tenant']->run(fn () => User::where('email', "admin@{$slug}.test")->update(['password' => bcrypt('password'), 'debe_cambiar_password' => false]));
        $this->info("Empresa '{$slug}' creada en {$r['dominio']} (admin@{$slug}.test / password).");

        return $r['tenant'];
    }

    /** Dominio de correo de los usuarios de la demo (el del admin existente, p. ej. empresa-demo.test). */
    private function correo(): string
    {
        return substr(strrchr((string) User::where('role', 'admin')->orderBy('id')->value('email'), '@'), 1) ?: 'empresa-demo.test';
    }
}
