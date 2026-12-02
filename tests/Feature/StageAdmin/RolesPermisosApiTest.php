<?php

namespace Tests\Feature\StageAdmin;

use App\Http\Middleware\EnsurePermiso;
use App\Models\User;
use App\Support\Permisos\CatalogoPermisos;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/** ADM-04 matriz de permisos: catálogo por ruta, roles de sistema y propios, y control de acceso. */
class RolesPermisosApiTest extends StageAdminTestCase
{
    /** Toda ruta autenticada de la API de la empresa está cubierta por un permiso (o es libre). */
    public function test_todas_las_rutas_autenticadas_tienen_permiso(): void
    {
        $sinPermiso = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($r) => in_array(EnsurePermiso::class, $r->gatherMiddleware(), true))
            ->map(fn ($r) => $r->getName() ?? $r->uri())
            ->reject(fn ($n) => in_array($n, CatalogoPermisos::LIBRES, true) || CatalogoPermisos::paraRuta($n))
            ->values()->all();

        $this->assertSame([], $sinPermiso, 'Rutas sin permiso en CatalogoPermisos: '.implode(', ', $sinPermiso));
        // Y ningún patrón del catálogo quedó apuntando a rutas que no existen.
        $nombres = collect(Route::getRoutes()->getRoutes())->map->getName()->filter();
        foreach (CatalogoPermisos::PERMISOS as $codigo => $p) {
            foreach ($p['rutas'] as $patron) {
                $this->assertTrue($nombres->contains(fn ($n) => Str::is($patron, $n)), "{$codigo}: {$patron} no cubre ninguna ruta");
            }
        }
    }

    public function test_roles_propios_matriz_editable_y_acceso_por_permiso(): void
    {
        $this->empresa('test-sa-roles');
        $this->usuario('admin@sa-rol.test');
        $this->usuario('caja@sa-rol.test', 'cajero');
        $sup = $this->usuario('sup@sa-rol.test', 'operador');
        $this->usuario('com@sa-rol.test', 'merchant');
        $admin = $this->token('admin@sa-rol.test');
        $a = "{$this->base}/admin";

        // Catálogo y roles de sistema (los de hoy: el acceso no cambia hasta que se edite la matriz).
        $this->como($admin)->getJson("{$a}/permisos")->assertOk()->assertJsonPath('data.0.modulo', 'LOG')
            ->assertJsonPath('data.0.permisos.0.codigo', 'guia.ver');
        $roles = $this->como($admin)->getJson("{$a}/roles")->assertOk()->assertJsonCount(8, 'data')
            ->assertJsonPath('data.0.codigo', 'admin')->assertJsonPath('data.0.editable', false)
            ->collect('data')->keyBy('codigo');
        $this->assertContains('factura.gestionar', $roles['cajero']['permisos']);
        $this->assertNotContains('comercio.api', $roles['admin']['permisos']);

        $this->como($admin)->getJson("{$this->base}/me")->assertOk()->assertJsonPath('permisos', CatalogoPermisos::deAdmin());
        $tCaja = $this->token('caja@sa-rol.test');
        $this->como($tCaja)->getJson("{$this->base}/facturas")->assertOk();
        $this->como($tCaja)->getJson("{$a}/tablero")->assertForbidden()->assertJsonPath('codigo', 'SIN_PERMISO')->assertJsonPath('permiso', 'tablero.ver');
        // El admin no entra al portal de comercios (es de otro módulo).
        $this->como($admin)->getJson("{$this->base}/merchant/shipments")->assertForbidden();

        // Rol propio: supervisor de operaciones (usuarios + bandeja de excepciones + ver guías).
        $this->como($admin)->postJson("{$a}/roles", ['codigo' => 'Supervisor_Log', 'nombre' => 'Supervisor', 'permisos' => ['inventado']])
            ->assertUnprocessable()->assertJsonValidationErrors('permisos.0');
        $supervisor = $this->como($admin)->postJson("{$a}/roles", [
            'codigo' => 'Supervisor_Log', 'nombre' => 'Supervisor de operaciones', 'permisos' => ['usuario.gestionar', 'excepcion.gestionar', 'guia.ver'],
        ])->assertCreated()->assertJsonPath('data.codigo', 'supervisor_log')->assertJsonPath('data.es_sistema', false)
            ->assertJsonPath('data.matriz.0.permisos.0', ['codigo' => 'guia.ver', 'activo' => true])
            ->json('data.id');
        $this->como($admin)->patchJson("{$a}/usuarios/{$sup}", ['role' => 'supervisor_log'])->assertOk()->assertJsonPath('data.role', 'supervisor_log');
        $this->como($admin)->patchJson("{$a}/usuarios/{$sup}", ['role' => 'jefe'])->assertUnprocessable()->assertJsonValidationErrors('role');

        $tSup = $this->token('sup@sa-rol.test');
        $this->como($tSup)->getJson("{$this->base}/me")->assertOk()->assertJsonPath('permisos', ['excepcion.gestionar', 'guia.ver', 'usuario.gestionar']);
        $this->como($tSup)->getJson("{$a}/usuarios")->assertOk();
        $this->como($tSup)->getJson("{$this->base}/excepciones")->assertOk();
        $this->como($tSup)->getJson("{$this->base}/shipments")->assertOk();
        $this->como($tSup)->getJson("{$a}/tablero")->assertForbidden();
        $this->como($tSup)->getJson("{$a}/roles")->assertOk(); // ve la matriz…
        $this->como($tSup)->patchJson("{$a}/roles/{$supervisor}", ['permisos' => CatalogoPermisos::deAdmin()])->assertForbidden(); // …pero no se la edita
        $this->como($tSup)->postJson("{$a}/usuarios", ['name' => 'X', 'email' => 'x@sa-rol.test', 'role' => 'admin'])
            ->assertUnprocessable()->assertJsonValidationErrors('role'); // ni crea admins

        // Editar la matriz de un rol de sistema: el cajero deja de facturar; queda el "último cambio".
        $cajero = $roles['cajero']['id'];
        $this->como($admin)->patchJson("{$a}/roles/{$cajero}", ['permisos' => array_values(array_diff($roles['cajero']['permisos'], ['factura.gestionar']))])
            ->assertOk()->assertJsonPath('data.ultimo_cambio.por', 'Admin')
            ->assertJsonPath('data.ultimo_cambio.descripcion', 'Permisos: -factura.gestionar');
        $this->como($tCaja)->getJson("{$this->base}/facturas")->assertForbidden();

        // Lo que no se puede: tocar la matriz del admin, borrar uno de sistema o uno con usuarios.
        $this->como($admin)->patchJson("{$a}/roles/{$roles['admin']['id']}", ['permisos' => []])->assertUnprocessable()->assertJsonValidationErrors('permisos');
        $this->como($admin)->deleteJson("{$a}/roles/{$cajero}")->assertUnprocessable()->assertJsonValidationErrors('rol');
        $this->como($admin)->deleteJson("{$a}/roles/{$supervisor}")->assertUnprocessable()->assertJsonValidationErrors('rol');
        $this->como($admin)->patchJson("{$a}/usuarios/{$sup}", ['role' => 'operador'])->assertOk();
        $this->como($admin)->deleteJson("{$a}/roles/{$supervisor}")->assertNoContent();
        $this->como($admin)->getJson("{$a}/roles")->assertOk()->assertJsonCount(8, 'data');
    }

    public function test_varios_roles_por_usuario_suman_permisos(): void
    {
        $this->empresa('test-sa-multirol');
        $this->usuario('admin@sa-mr.test');
        $ope = $this->usuario('ope@sa-mr.test', 'operador');
        $caja = $this->usuario('caja@sa-mr.test', 'cajero');
        $admin = $this->token('admin@sa-mr.test');
        $a = "{$this->base}/admin";

        // El operador también cubre la caja: rol adicional cajero (el principal repetido se ignora).
        $this->como($admin)->patchJson("{$a}/usuarios/{$ope}", ['roles_adicionales' => ['merchant']])->assertUnprocessable()->assertJsonValidationErrors('roles_adicionales.0.codigo');
        $this->como($admin)->patchJson("{$a}/usuarios/{$ope}", ['roles_adicionales' => ['operador', 'cajero']])->assertOk()
            ->assertJsonPath('data.role', 'operador')->assertJsonPath('data.roles_adicionales', [['codigo' => 'cajero', 'sucursal' => null]])
            ->assertJsonPath('data.permisos', fn ($p) => in_array('factura.gestionar', $p, true) && in_array('guia.crear', $p, true));
        $tOpe = $this->token('ope@sa-mr.test');
        $this->como($tOpe)->getJson("{$this->base}/me")->assertOk()->assertJsonPath('roles', ['operador', 'cajero']);
        $this->como($tOpe)->getJson("{$this->base}/facturas")->assertOk();          // del cajero
        $this->como($tOpe)->getJson("{$this->base}/excepciones")->assertOk();       // del operador
        $this->como($tOpe)->getJson("{$a}/tablero")->assertForbidden();             // de ninguno
        $this->como($admin)->getJson("{$a}/usuarios?role=cajero")->assertOk()->assertJsonCount(2, 'data');
        $roles = $this->como($admin)->getJson("{$a}/roles")->assertOk()->collect('data')->keyBy('codigo');
        $this->assertSame(2, $roles['cajero']['usuarios']);

        // Avisos por rol (motor de excepciones, flota, despachadores) también ven los adicionales.
        $this->assertEqualsCanonicalizing([$ope, $caja], $this->tenant->run(fn () => User::conRol('cajero')->pluck('id')->all()));
        tenancy()->end();

        // Un rol propio "rrhh" (usuarios) como adicional: puede gestionar usuarios pero no dar admin ni tocarse.
        $this->como($admin)->postJson("{$a}/roles", ['codigo' => 'rrhh', 'nombre' => 'RR.HH.', 'permisos' => ['usuario.gestionar']])->assertCreated();
        $this->como($admin)->patchJson("{$a}/usuarios/{$ope}", ['roles_adicionales' => ['cajero', 'rrhh']])->assertOk();
        $this->como($tOpe)->patchJson("{$a}/usuarios/{$caja}", ['roles_adicionales' => ['admin']])->assertUnprocessable()->assertJsonValidationErrors('roles_adicionales');
        $this->como($tOpe)->patchJson("{$a}/usuarios/{$ope}", ['roles_adicionales' => []])->assertUnprocessable()->assertJsonValidationErrors('roles_adicionales');
        $this->como($tOpe)->patchJson("{$a}/usuarios/{$caja}", ['roles_adicionales' => ['operador']])->assertOk(); // esto sí
        $rrhh = $this->como($admin)->getJson("{$a}/roles")->collect('data')->firstWhere('codigo', 'rrhh')['id'];
        $this->como($admin)->deleteJson("{$a}/roles/{$rrhh}")->assertUnprocessable()->assertJsonValidationErrors('rol'); // lo tiene como adicional

        // Admin como rol adicional: tiene todo; sacárselo le saca todo.
        $this->como($admin)->patchJson("{$a}/usuarios/{$caja}", ['roles_adicionales' => ['admin']])->assertOk();
        $tCaja = $this->token('caja@sa-mr.test');
        $this->como($tCaja)->getJson("{$this->base}/me")->assertOk()->assertJsonPath('permisos', CatalogoPermisos::deAdmin());
        $this->como($tCaja)->getJson("{$a}/tablero")->assertOk();
        $this->como($admin)->patchJson("{$a}/usuarios/{$caja}", ['roles_adicionales' => []])->assertOk();
        $this->como($tCaja)->getJson("{$a}/tablero")->assertForbidden();
        $this->como($tCaja)->getJson("{$this->base}/facturas")->assertOk();
    }
}
