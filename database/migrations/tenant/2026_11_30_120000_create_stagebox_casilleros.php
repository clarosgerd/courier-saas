<?php

use App\Support\Permisos\CatalogoPermisos;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * StageBOX · casillero internacional (Miami → Bolivia), bloque 1: tarifas en USD por kg cobrable,
 * tipo de cambio diario (el cobro es en Bs), casilleros de los clientes (código BOX1234) y las
 * prealertas que el cliente carga desde StageCLI antes de que su compra llegue al warehouse.
 * Rol de sistema "Operador de casillero" con los permisos del módulo BOX.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('box_tarifa', function (Blueprint $table) {
            $table->id();
            $table->string('nombre', 80);
            $table->enum('modalidad', ['AEREO', 'MARITIMO', 'EQUIPAJE']);
            $table->decimal('usd_kg', 10, 2);
            /** REAL: el peso de la balanza; MAYOR_REAL_VOL: el mayor entre real y volumétrico. */
            $table->enum('cobrable', ['REAL', 'MAYOR_REAL_VOL'])->default('MAYOR_REAL_VOL');
            $table->decimal('redondeo_kg', 5, 2)->default(0.5);
            $table->decimal('minimo_usd', 10, 2)->default(0);
            $table->boolean('activa')->default(true);
            $table->timestamps();
        });

        Schema::create('tipo_cambio', function (Blueprint $table) {
            $table->id();
            $table->date('fecha')->unique();
            $table->decimal('usd_bs', 8, 4);
            $table->foreignId('registrado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at')->useCurrent();
        });

        Schema::create('casillero', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 12)->unique();
            $table->foreignId('cliente_id')->unique()->constrained('cliente');
            /** Ciudad donde el cliente recibe sus compras en Bolivia. */
            $table->foreignId('ciudad_id')->constrained('ciudad');
            $table->foreignId('tarifa_id')->nullable()->constrained('box_tarifa')->nullOnDelete();
            $table->enum('estado', ['ACTIVO', 'SUSPENDIDO'])->default('ACTIVO');
            $table->timestamps();
        });

        Schema::create('prealerta', function (Blueprint $table) {
            $table->id();
            $table->foreignId('casillero_id')->constrained('casillero');
            $table->string('tienda', 80);
            /** Tracking de la tienda o del transportista en EE. UU. (lo que se escanea en Miami). */
            $table->string('tracking', 60)->index();
            $table->string('contenido', 200);
            $table->decimal('valor_usd', 10, 2);
            $table->string('categoria', 20)->default('GENERAL');
            $table->string('factura_url')->nullable();
            $table->enum('estado', ['PENDIENTE', 'RECIBIDA', 'ANULADA'])->default('PENDIENTE');
            $table->foreignUuid('guia_id')->nullable()->constrained('guia')->nullOnDelete();
            $table->timestamps();
        });

        if (! DB::table('rol')->where('codigo', 'operador_box')->exists() && isset(CatalogoPermisos::ROLES_SISTEMA['operador_box'])) {
            [$nombre, $descripcion] = CatalogoPermisos::ROLES_SISTEMA['operador_box'];
            DB::table('rol')->insert(['codigo' => 'operador_box', 'nombre' => $nombre, 'descripcion' => $descripcion, 'es_sistema' => true,
                'created_at' => now(), 'updated_at' => now()]);
        }
        $id = DB::table('rol')->where('codigo', 'operador_box')->value('id');
        foreach ($id ? (CatalogoPermisos::PREDETERMINADOS['operador_box'] ?? []) : [] as $p) {
            if (CatalogoPermisos::existe($p)) {
                DB::table('rol_permiso')->insertOrIgnore(['rol_id' => $id, 'permiso' => $p]);
            }
        }
    }

    public function down(): void
    {
        DB::table('rol_permiso')->where('permiso', 'like', 'box.%')->delete();
        Schema::dropIfExists('prealerta');
        Schema::dropIfExists('casillero');
        Schema::dropIfExists('tipo_cambio');
        Schema::dropIfExists('box_tarifa');
    }
};
