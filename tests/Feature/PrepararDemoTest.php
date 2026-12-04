<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Guia;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\StageAdmin\StageAdminTestCase;

/** `demo:preparar`: carga los datos de ejemplo de la demo v2 y se puede correr de nuevo sin duplicar. */
class PrepararDemoTest extends StageAdminTestCase
{
    public function test_carga_los_datos_de_la_demo_y_es_idempotente(): void
    {
        $this->empresa('test-demo-preparar');
        $this->usuario('admin@demo.test');

        $this->artisan('demo:preparar', ['tenant' => 'test-demo-preparar'])->assertSuccessful();
        tenancy()->end();
        $this->artisan('demo:preparar', ['tenant' => 'test-demo-preparar'])->assertSuccessful();
        tenancy()->end();

        $this->tenant->run(function () {
            $this->assertSame(['CBB', 'EAL', 'LPZ', 'PTI', 'SCN', 'SCZ', 'SRE'], Branch::orderBy('abreviatura')->pluck('abreviatura')->all());
            $this->assertSame('SIMPLIFICADO', Branch::where('abreviatura', 'SRE')->value('modo_operacion'));
            $this->assertSame('agente_movil', User::where('email', 'maria@demo.test')->value('role'));
            $this->assertSame(4, Guia::where('descripcion', 'like', 'DEMO %')->count());
            $this->assertSame(52, DB::table('cupon')->count());
            $this->assertSame(1, DB::table('rango_numeracion')->where('talonario', true)->count());
            $this->assertSame(25, DB::table('tarifa_rango')->count());
            $this->assertSame(40, DB::table('ubicacion_almacen')->count());
        });
        // Los usuarios de la demo entran con "password".
        $this->token('maria@demo.test', 'password');
    }

    /** Entorno local de un desarrollador nuevo: con --crear da de alta la empresa y la deja lista. */
    public function test_con_crear_da_de_alta_la_empresa_y_su_admin(): void
    {
        try {
            $this->artisan('demo:preparar', ['tenant' => 'test-demo-crear', '--crear' => true])->assertSuccessful();
            tenancy()->end();
            $t = Tenant::findOrFail('test-demo-crear');
            $this->assertSame('test-demo-crear.'.parse_url(config('app.url'), PHP_URL_HOST), $t->domains()->value('domain'));
            $t->run(function () {
                $admin = User::where('email', 'admin@test-demo-crear.test')->firstOrFail();
                $this->assertTrue(Hash::check('password', $admin->password));
                $this->assertFalse((bool) $admin->debe_cambiar_password);
                $this->assertSame(7, Branch::where('abreviatura', '<>', '')->count());
            });
        } finally {
            tenancy()->end();
            Tenant::find('test-demo-crear')?->delete();
        }
    }
}
