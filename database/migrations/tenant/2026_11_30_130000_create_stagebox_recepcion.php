<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * StageBOX · bloque 2: recepción en el warehouse de Miami y paquetes sin identificar.
 *
 * - `branches.tipo` suma WAREHOUSE (el warehouse de Miami) y el catálogo de la empresa suma Miami
 *   (país US, inactiva: no aparece en cotizadores ni listas de ciudades de Bolivia).
 * - `guia.tipo` suma BOX y la numeración suma su propio tipo (UBB-B00000001).
 * - `box_paquete`: lo propio del paquete del casillero (tienda, tracking, contenido, valor, medidas,
 *   peso cobrable, tarifa e importes USD/Bs, fotos, estado). Sin cliente identificado no tiene guía
 *   todavía: queda SIN_IDENTIFICAR hasta que se asigna a un casillero.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE branches DROP CONSTRAINT IF EXISTS branches_tipo_check');
        DB::statement("ALTER TABLE branches ADD CONSTRAINT branches_tipo_check CHECK (tipo::text = ANY (ARRAY['OFICINA','HUB','ALMACEN','AEROPUERTO','AGENCIA','WAREHOUSE']::text[]))");
        DB::statement('ALTER TABLE guia DROP CONSTRAINT IF EXISTS guia_tipo_check');
        DB::statement("ALTER TABLE guia ADD CONSTRAINT guia_tipo_check CHECK (tipo::text = ANY (ARRAY['COURRIER','AWB','BOX']::text[]))");
        DB::statement('ALTER TABLE rango_numeracion DROP CONSTRAINT IF EXISTS rango_numeracion_tipo_check');
        DB::statement("ALTER TABLE rango_numeracion ADD CONSTRAINT rango_numeracion_tipo_check CHECK (tipo::text = ANY (ARRAY['GUIA','AWB','CONTENEDOR','MANIFIESTO','DESPACHO','BOX']::text[]))");

        DB::table('pais')->insertOrIgnore(['codigo' => 'US', 'nombre' => 'Estados Unidos', 'prefijo_tel' => '+1']);
        if (! DB::table('ciudad')->where('codigo', 'MIA')->exists()) {
            DB::table('ciudad')->insert(['codigo' => 'MIA', 'nombre' => 'Miami', 'departamento' => 'Florida', 'pais_codigo' => 'US', 'zona_horaria' => 'America/New_York', 'activo' => false]);
        }

        Schema::create('box_paquete', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('numero')->unique();
            $table->string('codigo', 30)->unique();
            $table->foreignId('sucursal_id')->constrained('branches');
            $table->foreignId('casillero_id')->nullable()->constrained('casillero')->nullOnDelete();
            $table->foreignId('prealerta_id')->nullable()->constrained('prealerta')->nullOnDelete();
            $table->foreignUuid('guia_id')->nullable()->unique()->constrained('guia')->nullOnDelete();
            $table->string('tracking', 60)->index();
            /** Nombre que trae la etiqueta (para identificar los que llegan sin prealerta). */
            $table->string('etiqueta_nombre', 150)->nullable();
            $table->string('tienda', 80)->nullable();
            $table->string('contenido', 200)->nullable();
            $table->decimal('valor_usd', 10, 2)->nullable();
            $table->string('categoria', 20)->default('GENERAL');
            $table->decimal('peso_kg', 10, 3);
            $table->decimal('largo_cm', 8, 2)->nullable();
            $table->decimal('ancho_cm', 8, 2)->nullable();
            $table->decimal('alto_cm', 8, 2)->nullable();
            $table->decimal('peso_volumetrico_kg', 10, 3)->nullable();
            $table->decimal('peso_cobrable_kg', 10, 2)->nullable();
            $table->foreignId('tarifa_id')->nullable()->constrained('box_tarifa')->nullOnDelete();
            $table->decimal('usd_kg', 10, 2)->nullable();
            $table->decimal('importe_usd', 12, 2)->nullable();
            $table->decimal('tipo_cambio', 8, 4)->nullable();
            $table->decimal('importe_bs', 12, 2)->nullable();
            $table->jsonb('fotos');
            $table->enum('estado', ['SIN_IDENTIFICAR', 'EN_MIAMI', 'EMBARCADO', 'EN_ADUANA', 'LIBERADO', 'EN_BOLIVIA', 'ENTREGADO', 'DESCARTADO'])->default('EN_MIAMI');
            $table->text('observaciones')->nullable();
            $table->timestampTz('recibido_en');
            $table->foreignId('recibido_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('identificado_en')->nullable();
            $table->timestamps();
        });

        $id = DB::table('rol')->where('codigo', 'operador_box')->value('id');
        foreach ($id ? ['box.recibir', 'box.identificar'] : [] as $p) {
            DB::table('rol_permiso')->insertOrIgnore(['rol_id' => $id, 'permiso' => $p]);
        }
    }

    public function down(): void
    {
        DB::table('rol_permiso')->whereIn('permiso', ['box.recibir', 'box.identificar'])->delete();
        Schema::dropIfExists('box_paquete');
        DB::table('ciudad')->where('codigo', 'MIA')->whereNotExists(fn ($q) => $q->from('guia')->whereColumn('guia.ciudad_origen_id', 'ciudad.id'))->delete();
        DB::statement('ALTER TABLE rango_numeracion DROP CONSTRAINT IF EXISTS rango_numeracion_tipo_check');
        DB::statement("ALTER TABLE rango_numeracion ADD CONSTRAINT rango_numeracion_tipo_check CHECK (tipo::text = ANY (ARRAY['GUIA','AWB','CONTENEDOR','MANIFIESTO','DESPACHO']::text[]))");
        DB::statement('ALTER TABLE guia DROP CONSTRAINT IF EXISTS guia_tipo_check');
        DB::statement("ALTER TABLE guia ADD CONSTRAINT guia_tipo_check CHECK (tipo::text = ANY (ARRAY['COURRIER','AWB']::text[]))");
        DB::statement('ALTER TABLE branches DROP CONSTRAINT IF EXISTS branches_tipo_check');
        DB::statement("ALTER TABLE branches ADD CONSTRAINT branches_tipo_check CHECK (tipo::text = ANY (ARRAY['OFICINA','HUB','ALMACEN','AEROPUERTO','AGENCIA']::text[]))");
    }
};
