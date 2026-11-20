<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 2 -- `guia` (STAGE_CARGO_modelo_v5.sql sección 8), el reemplazo de
 * `shipments` (T05/T17/T18/T45...). Es la tabla más grande del dominio y la
 * que más referencias a fases futuras tenía en el .sql original; lo que esa
 * fase todavía no construye queda como columna sin FK (comentado abajo en
 * cada caso), igual que ya se hizo con cliente.tarifario_id en la fase 1:
 *
 * - `servicio_id` (fase 3, Tarifas): NOT NULL en el .sql -> nullable acá.
 * - `zona_entrega_id` (fase 5, Operación de campo): sin FK todavía.
 * - `sucursal_retiro_id` sí tiene FK real -> `branches` ya existe.
 * - `cliente_id` SÍ es NOT NULL, igual que el .sql -- es el reemplazo real de
 *   `shipments.merchant_id` (que era nullable). La migración de datos
 *   (siguiente archivo) resuelve esto para los shipments reales que no
 *   tenían merchant_id (ver su comentario).
 *
 * `id` es UUID (no bigint): ver 2026_11_20_100000_enable_pgcrypto_extension.php.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('guia', function (Blueprint $table) {
            // $table->uuid('id')->primary() deferiría el PRIMARY KEY hasta después
            // de TODOS los foreign key de esta misma Schema::create (Laravel resuelve
            // los modificadores fluent como ->primary() al final, via
            // addFluentIndexes(), después de que el closure ya agregó los
            // ->constrained() explícitos) -- revienta justo en el FK autoreferenciado
            // de abajo (guia_original_id) porque Postgres todavía no ve ningún
            // constraint único en "guia"."id" en ese punto. $table->primary('id')
            // explícito sí se encola de inmediato, en el lugar correcto.
            $table->uuid('id')->default(DB::raw('gen_random_uuid()'));
            $table->primary('id');
            $table->unsignedBigInteger('numero');
            $table->smallInteger('digito_verif');
            $table->enum('tipo', ['COURRIER', 'AWB'])->default('COURRIER');
            $table->enum('canal', ['WEB', 'APP', 'CALLCENTER', 'MOSTRADOR', 'API'])->default('WEB');
            $table->char('estado', 3)->default('PRE');
            $table->foreign('estado')->references('codigo')->on('estado_tracking');

            $table->foreignId('cliente_id')->constrained('cliente');
            $table->foreignId('cliente_usuario_id')->nullable()->constrained('cliente_usuario')->nullOnDelete();
            $table->foreignId('direccion_recojo_id')->nullable()->constrained('direccion')->nullOnDelete();
            $table->foreignId('contacto_destino_id')->nullable()->constrained('contacto')->nullOnDelete();
            $table->foreignId('direccion_entrega_id')->nullable()->constrained('direccion')->nullOnDelete();

            $table->jsonb('remitente');
            $table->jsonb('destinatario');
            $table->geography('punto_entrega', subtype: 'point', srid: 4326)->nullable();
            $table->unsignedBigInteger('zona_entrega_id')->nullable(); // FK en fase 5 (zona_reparto)

            $table->unsignedBigInteger('servicio_id')->nullable(); // FK en fase 3 (servicio)
            $table->foreignId('sucursal_origen_id')->constrained('branches');
            $table->foreignId('sucursal_destino_id')->constrained('branches');
            $table->foreignId('ciudad_origen_id')->constrained('ciudad');
            $table->foreignId('ciudad_destino_id')->constrained('ciudad');
            $table->decimal('distancia_km', 8, 2)->nullable();

            $table->text('descripcion')->nullable();
            $table->string('tipo_carga', 10)->nullable();
            $table->foreign('tipo_carga')->references('codigo')->on('tipo_carga');
            $table->smallInteger('total_piezas')->default(0);
            $table->decimal('peso_real_kg', 10, 2)->nullable();
            $table->decimal('peso_volumetrico_kg', 10, 2)->nullable();
            $table->decimal('peso_tarifable_kg', 10, 2)->nullable();

            $table->enum('modalidad_pago', ['PREPAGO', 'COLLECT', 'COD', 'CREDITO']);
            $table->decimal('importe_flete', 12, 2)->default(0);
            $table->decimal('importe_recargos', 12, 2)->default(0);
            $table->boolean('asegurado')->default(false);
            $table->decimal('importe_seguro', 12, 2)->default(0);
            $table->decimal('importe_total', 12, 2)->default(0);
            $table->decimal('valor_declarado', 12, 2)->default(0);
            $table->decimal('monto_cod', 12, 2)->default(0);
            $table->boolean('tarifa_confirmada')->default(false);

            $table->string('codigo_ruteo', 20)->nullable();
            $table->timestampTz('ventana_solicitada_desde')->nullable();
            $table->timestampTz('ventana_solicitada_hasta')->nullable();
            $table->timestampTz('ventana_desde')->nullable();
            $table->timestampTz('ventana_hasta')->nullable();
            $table->boolean('permite_cambios_destinatario')->default(true);
            $table->foreignId('sucursal_retiro_id')->nullable()->constrained('branches')->nullOnDelete();

            $table->foreignUuid('guia_original_id')->nullable()->constrained('guia')->nullOnDelete();
            $table->boolean('es_retorno')->default(false);

            $table->date('fecha_estimada')->nullable();
            $table->smallInteger('intentos_entrega')->default(0);
            $table->timestampTz('entregada_en')->nullable();
            $table->text('anulada_motivo')->nullable();
            $table->char('awb_prefijo', 3)->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['tipo', 'numero']);
            $table->index('estado');
            $table->index(['sucursal_destino_id', 'estado']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE guia ADD CONSTRAINT guia_montos_check
            CHECK (importe_total >= 0 AND valor_declarado >= 0 AND monto_cod >= 0)
        SQL);
        DB::statement("ALTER TABLE guia ADD CONSTRAINT guia_cod_check CHECK (modalidad_pago <> 'COD' OR monto_cod > 0)");
        DB::statement("ALTER TABLE guia ADD CONSTRAINT guia_awb_check CHECK (tipo <> 'AWB' OR awb_prefijo IS NOT NULL)");
        DB::statement('ALTER TABLE guia ADD CONSTRAINT guia_retorno_check CHECK (NOT es_retorno OR guia_original_id IS NOT NULL)');
    }

    public function down(): void
    {
        Schema::dropIfExists('guia');
    }
};
