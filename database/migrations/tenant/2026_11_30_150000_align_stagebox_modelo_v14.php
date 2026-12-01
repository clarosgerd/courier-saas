<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * StageBOX alineado con el modelo de datos v14 (especificación v2, BOX-01 a BOX-06).
 *
 * - `categoria_contenido`: catálogo común de categorías (normal, comestible, refrigerado,
 *   electrónico, peligroso, pesado, frágil, animal vivo) con qué transporte admiten.
 * - Tarifa: mínimo en kg, factor volumétrico propio, predeterminada, vigencia; modalidad TODAS /
 *   AEREO_CARGA / MARITIMO / EQUIPAJE.
 * - Tipo de cambio: compra y venta (se cobra con la venta).
 * - Casillero: número (código BOX1234), warehouse y sucursal de destino en Bolivia; estado CERRADO.
 * - Prealerta: transportista en EE. UU.; CANCELADA en lugar de ANULADA.
 * - Paquete: DEVUELTO (a la tienda) en lugar de DESCARTADO.
 * - Embarque: CERRADO, EN_TRANSITO (antes SALIO) y ANULADO; documento de transporte, transportista,
 *   DUI, costo del flete y llegada estimada.
 * - `documento_aduana` (antes box_embarque_documento): del embarque o de un paquete.
 */
return new class extends Migration
{
    private function check(string $tabla, string $columna, array $valores): void
    {
        DB::statement("ALTER TABLE {$tabla} DROP CONSTRAINT IF EXISTS {$tabla}_{$columna}_check");
        DB::statement("ALTER TABLE {$tabla} ADD CONSTRAINT {$tabla}_{$columna}_check CHECK ({$columna}::text = ANY (ARRAY['".implode("','", $valores)."']::text[]))");
    }

    public function up(): void
    {
        Schema::create('categoria_contenido', function (Blueprint $table) {
            $table->string('codigo', 12)->primary();
            $table->string('descripcion', 60);
            $table->boolean('admite_aereo');
            $table->boolean('admite_terrestre');
            $table->boolean('aceptada_por_defecto')->default(true);
            $table->string('etiqueta', 16)->nullable();
            $table->smallInteger('orden')->default(0);
        });
        DB::table('categoria_contenido')->insert([
            ['codigo' => 'NORMAL', 'descripcion' => 'Normal', 'admite_aereo' => true, 'admite_terrestre' => true, 'aceptada_por_defecto' => true, 'etiqueta' => null, 'orden' => 1],
            ['codigo' => 'COMESTIBLE', 'descripcion' => 'Comestibles', 'admite_aereo' => true, 'admite_terrestre' => true, 'aceptada_por_defecto' => true, 'etiqueta' => 'COMESTIBLE', 'orden' => 2],
            ['codigo' => 'REFRIGERADO', 'descripcion' => 'Refrigerados', 'admite_aereo' => true, 'admite_terrestre' => true, 'aceptada_por_defecto' => true, 'etiqueta' => 'REFRIGERADO', 'orden' => 3],
            ['codigo' => 'ELECTRONICO', 'descripcion' => 'Electrónicos', 'admite_aereo' => true, 'admite_terrestre' => true, 'aceptada_por_defecto' => true, 'etiqueta' => null, 'orden' => 4],
            ['codigo' => 'PELIGROSO', 'descripcion' => 'Peligrosos', 'admite_aereo' => false, 'admite_terrestre' => true, 'aceptada_por_defecto' => true, 'etiqueta' => 'PELIGROSO', 'orden' => 5],
            ['codigo' => 'PESADO', 'descripcion' => 'Pesado', 'admite_aereo' => false, 'admite_terrestre' => true, 'aceptada_por_defecto' => true, 'etiqueta' => 'PESADO', 'orden' => 6],
            ['codigo' => 'FRAGIL', 'descripcion' => 'Frágil o vulnerable', 'admite_aereo' => true, 'admite_terrestre' => true, 'aceptada_por_defecto' => true, 'etiqueta' => 'FRÁGIL', 'orden' => 7],
            ['codigo' => 'ANIMAL_VIVO', 'descripcion' => 'Animales vivos', 'admite_aereo' => false, 'admite_terrestre' => false, 'aceptada_por_defecto' => false, 'etiqueta' => 'ANIMAL VIVO', 'orden' => 8],
        ]);
        $categorias = "CASE categoria WHEN 'ELECTRONICOS' THEN 'ELECTRONICO' WHEN 'NORMAL' THEN 'NORMAL' ELSE 'NORMAL' END";

        // Tarifa
        Schema::table('box_tarifa', function (Blueprint $table) {
            $table->decimal('minimo_kg', 6, 2)->default(1);
            $table->decimal('factor_volumetrico', 8, 2)->default(6000);
            $table->boolean('predeterminada')->default(false);
            $table->date('vigente_desde')->nullable();
        });
        DB::statement('ALTER TABLE box_tarifa DROP CONSTRAINT IF EXISTS box_tarifa_modalidad_check');
        DB::table('box_tarifa')->where('modalidad', 'AEREO')->update(['modalidad' => 'AEREO_CARGA']);
        $this->check('box_tarifa', 'modalidad', ['TODAS', 'AEREO_CARGA', 'MARITIMO', 'EQUIPAJE']);
        Schema::table('box_tarifa', fn (Blueprint $table) => $table->dropColumn('minimo_usd'));

        // Tipo de cambio: compra y venta
        Schema::table('tipo_cambio', fn (Blueprint $table) => $table->renameColumn('usd_bs', 'venta'));
        Schema::table('tipo_cambio', fn (Blueprint $table) => $table->decimal('compra', 8, 4)->nullable());
        DB::statement('UPDATE tipo_cambio SET compra = venta');
        DB::statement('ALTER TABLE tipo_cambio ALTER COLUMN compra SET NOT NULL');

        // Casillero: número, warehouse y sucursal de destino
        Schema::table('casillero', function (Blueprint $table) {
            $table->integer('numero')->nullable();
            $table->foreignId('warehouse_id')->nullable()->constrained('branches');
            $table->foreignId('sucursal_destino_id')->nullable()->constrained('branches');
        });
        DB::statement("UPDATE casillero SET numero = NULLIF(regexp_replace(codigo, '\\D', '', 'g'), '')::int");
        DB::statement("UPDATE casillero c SET warehouse_id = (SELECT id FROM branches WHERE tipo = 'WAREHOUSE' ORDER BY id LIMIT 1),
            sucursal_destino_id = (SELECT b.id FROM branches b WHERE b.ciudad_id = c.ciudad_id AND b.tipo <> 'WAREHOUSE' ORDER BY (b.tipo <> 'OFICINA'), b.id LIMIT 1)");
        Schema::table('casillero', function (Blueprint $table) {
            $table->dropConstrainedForeignId('ciudad_id');
            $table->unique('numero');
        });
        DB::statement('ALTER TABLE casillero DROP CONSTRAINT IF EXISTS casillero_estado_check');
        $this->check('casillero', 'estado', ['ACTIVO', 'SUSPENDIDO', 'CERRADO']);

        // Prealerta
        Schema::table('prealerta', fn (Blueprint $table) => $table->string('transportista_ext', 20)->nullable());
        DB::statement('ALTER TABLE prealerta DROP CONSTRAINT IF EXISTS prealerta_estado_check');
        DB::table('prealerta')->where('estado', 'ANULADA')->update(['estado' => 'CANCELADA']);
        $this->check('prealerta', 'estado', ['PENDIENTE', 'RECIBIDA', 'CANCELADA']);
        DB::statement("UPDATE prealerta SET categoria = {$categorias}");
        DB::statement("ALTER TABLE prealerta ALTER COLUMN categoria SET DEFAULT 'NORMAL'");

        // Paquete
        DB::statement('ALTER TABLE box_paquete DROP CONSTRAINT IF EXISTS box_paquete_estado_check');
        DB::table('box_paquete')->where('estado', 'DESCARTADO')->update(['estado' => 'DEVUELTO']);
        $this->check('box_paquete', 'estado', ['SIN_IDENTIFICAR', 'EN_MIAMI', 'EMBARCADO', 'EN_ADUANA', 'LIBERADO', 'EN_BOLIVIA', 'ENTREGADO', 'DEVUELTO']);
        DB::statement("UPDATE box_paquete SET categoria = {$categorias}");
        DB::statement("ALTER TABLE box_paquete ALTER COLUMN categoria SET DEFAULT 'NORMAL'");

        // Embarque
        Schema::table('box_embarque', function (Blueprint $table) {
            $table->renameColumn('guia_transporte', 'documento_transporte');
            $table->renameColumn('salio_en', 'salida_en');
        });
        Schema::table('box_embarque', function (Blueprint $table) {
            $table->string('transportista', 120)->nullable();
            $table->string('dui_numero', 40)->nullable();
            $table->decimal('costo_flete_usd', 12, 2)->nullable();
            $table->timestampTz('llegada_estimada')->nullable();
            $table->timestampTz('cerrado_en')->nullable();
            $table->timestampTz('anulado_en')->nullable();
        });
        DB::statement('ALTER TABLE box_embarque DROP CONSTRAINT IF EXISTS box_embarque_estado_check');
        DB::statement('ALTER TABLE box_embarque DROP CONSTRAINT IF EXISTS box_embarque_modalidad_check');
        DB::table('box_embarque')->where('estado', 'SALIO')->update(['estado' => 'EN_TRANSITO']);
        DB::table('box_embarque')->where('modalidad', 'AEREO')->update(['modalidad' => 'AEREO_CARGA']);
        $this->check('box_embarque', 'estado', ['ABIERTO', 'CERRADO', 'EN_TRANSITO', 'EN_ADUANA', 'LIBERADO', 'RECIBIDO', 'ANULADO']);
        $this->check('box_embarque', 'modalidad', ['AEREO_CARGA', 'MARITIMO', 'EQUIPAJE']);

        // Documentos de aduana: del embarque o de un paquete
        Schema::rename('box_embarque_documento', 'documento_aduana');
        DB::statement('ALTER TABLE documento_aduana DROP CONSTRAINT IF EXISTS box_embarque_documento_tipo_check');
        DB::table('documento_aduana')->where('tipo', 'GUIA_TRANSPORTE')->update(['tipo' => 'GUIA_AEREA']);
        $this->check('documento_aduana', 'tipo', ['FACTURA_COMPRA', 'DUI', 'MANIFIESTO', 'GUIA_AEREA', 'BL', 'PERMISO', 'OTRO']);
        Schema::table('documento_aduana', function (Blueprint $table) {
            $table->foreignId('paquete_id')->nullable()->constrained('box_paquete')->cascadeOnDelete();
            $table->string('numero', 60)->nullable();
        });
        DB::statement('ALTER TABLE documento_aduana ALTER COLUMN embarque_id DROP NOT NULL');
        DB::statement('ALTER TABLE documento_aduana ADD CONSTRAINT documento_aduana_embarque_o_paquete_check CHECK (num_nonnulls(embarque_id, paquete_id) = 1)');
    }

    public function down(): void
    {
        // Alineación de esquema sin vuelta atrás segura (renombres y datos convertidos).
    }
};
