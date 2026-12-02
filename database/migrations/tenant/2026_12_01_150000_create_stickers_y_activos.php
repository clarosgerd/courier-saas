<?php

use App\Support\Permisos\CatalogoPermisos;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Contingencia de etiquetas (modelo v14, sección 14g): ADM-27 stickers prenumerados, ADM-28 activos,
 * MSG-22 sin impresora y LOG-22 regularización.
 *
 * - `pieza.etiqueta_estado`: PENDIENTE (sin sticker), IMPRESA (del sistema), PRENUMERADA (del kit),
 *   MANUAL (número escrito a mano: hay que regularizarlo antes de consolidar) o ROTULO (modo
 *   simplificado). `etiqueta_codigo`: el código del sticker del kit, que también se lee.
 * - Lotes de stickers que se mandan a fabricar (series sin superposición), sus rollos (L0001-R001)
 *   asignados a un mensajero o a una sucursal, y cada sticker usado con su pieza.
 * - Número escrito a mano con foto, hasta que la oficina pega el sticker definitivo.
 * - Impresoras, lectores, celulares, balanzas y tabletas como activos, con su historial, y los
 *   pedidos de impresora de repuesto del mensajero.
 */
return new class extends Migration
{
    private const NUEVOS = [
        'mensajero' => ['etiqueta.contingencia'],
        'despachador' => ['etiquetas.regularizar'],
    ];

    public function up(): void
    {
        Schema::table('pieza', function (Blueprint $table) {
            $table->string('etiqueta_estado', 12)->default('PENDIENTE');
            $table->string('etiqueta_codigo', 20)->nullable();
        });
        DB::statement("UPDATE pieza SET etiqueta_estado = 'IMPRESA' WHERE etiqueta_impresa");
        DB::statement("ALTER TABLE pieza ADD CONSTRAINT pieza_etiqueta_estado_check CHECK (etiqueta_estado IN ('PENDIENTE', 'IMPRESA', 'PRENUMERADA', 'MANUAL', 'ROTULO'))");
        DB::statement('CREATE UNIQUE INDEX pieza_etiqueta_codigo_unique ON pieza (etiqueta_codigo) WHERE etiqueta_codigo IS NOT NULL');
        // Imprimir la etiqueta del sistema (donde sea que se marque `etiqueta_impresa`) la deja IMPRESA.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION fn_pieza_etiqueta_impresa() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
              IF NEW.etiqueta_impresa AND NEW.etiqueta_estado = 'PENDIENTE' THEN NEW.etiqueta_estado := 'IMPRESA'; END IF;
              RETURN NEW;
            END $$;
            CREATE TRIGGER tg_pieza_etiqueta_impresa BEFORE INSERT OR UPDATE OF etiqueta_impresa ON pieza FOR EACH ROW EXECUTE FUNCTION fn_pieza_etiqueta_impresa();
            SQL);

        Schema::create('lote_etiquetas', function (Blueprint $table) {
            $table->id();
            $table->integer('numero')->unique();
            $table->string('formato', 8);
            $table->bigInteger('serie_desde');
            $table->bigInteger('serie_hasta');
            $table->integer('por_rollo')->default(100);
            $table->string('proveedor', 120)->nullable();
            $table->decimal('costo_total', 12, 2)->nullable();
            $table->string('estado', 12)->default('BORRADOR');
            $table->foreignId('solicitado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('enviado_en')->nullable();
            $table->timestampTz('recibido_en')->nullable();
            $table->text('observaciones')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
        DB::statement('ALTER TABLE lote_etiquetas ADD COLUMN cantidad integer GENERATED ALWAYS AS ((serie_hasta - serie_desde + 1)::int) STORED');
        DB::statement(<<<'SQL'
            ALTER TABLE lote_etiquetas
              ADD CONSTRAINT lote_etiquetas_formato_check CHECK (formato IN ('10X5', '10X10', '10X15')),
              ADD CONSTRAINT lote_etiquetas_estado_check CHECK (estado IN ('BORRADOR', 'EN_IMPRENTA', 'RECIBIDO', 'ANULADO')),
              ADD CONSTRAINT lote_etiquetas_serie_check CHECK (serie_desde > 0 AND serie_hasta >= serie_desde),
              ADD CONSTRAINT lote_etiquetas_por_rollo_check CHECK (por_rollo > 0),
              ADD CONSTRAINT lote_etiquetas_sin_superposicion EXCLUDE USING gist (int8range(serie_desde, serie_hasta, '[]') WITH &&) WHERE (estado <> 'ANULADO')
            SQL);

        Schema::create('rollo_etiquetas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lote_id')->constrained('lote_etiquetas');
            $table->string('codigo', 20)->unique();
            $table->bigInteger('serie_desde');
            $table->bigInteger('serie_hasta');
            $table->string('estado', 12)->default('EN_ALMACEN');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('sucursal_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('asignado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('asignado_en')->nullable();
            $table->text('observacion')->nullable();
        });
        DB::statement(<<<'SQL'
            ALTER TABLE rollo_etiquetas
              ADD CONSTRAINT rollo_etiquetas_estado_check CHECK (estado IN ('EN_ALMACEN', 'ASIGNADO', 'AGOTADO', 'PERDIDO', 'ANULADO')),
              ADD CONSTRAINT rollo_etiquetas_serie_check CHECK (serie_hasta >= serie_desde),
              ADD CONSTRAINT rollo_etiquetas_asignado_check CHECK (estado <> 'ASIGNADO' OR num_nonnulls(user_id, sucursal_id) >= 1)
            SQL);

        Schema::create('etiqueta_uso', function (Blueprint $table) {
            $table->bigInteger('serie')->primary();
            $table->string('codigo', 20)->unique();
            $table->foreignId('rollo_id')->constrained('rollo_etiquetas');
            $table->foreignUuid('pieza_id')->constrained('pieza');
            $table->foreignId('usado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('usado_en')->useCurrent();
            $table->string('estado', 8)->default('USADA');
        });
        DB::statement("ALTER TABLE etiqueta_uso ADD CONSTRAINT etiqueta_uso_estado_check CHECK (estado IN ('USADA', 'ANULADA'))");
        DB::statement("CREATE UNIQUE INDEX etiqueta_uso_pieza_unique ON etiqueta_uso (pieza_id) WHERE estado = 'USADA'");

        Schema::create('etiqueta_manual', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('pieza_id')->constrained('pieza');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('texto_escrito', 30);
            $table->text('foto_url');
            $table->string('motivo', 12);
            $table->timestampTz('creada_en')->useCurrent();
            $table->timestampTz('regularizada_en')->nullable();
            $table->foreignId('regularizada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->string('forma', 12)->nullable();
        });
        DB::statement(<<<'SQL'
            ALTER TABLE etiqueta_manual
              ADD CONSTRAINT etiqueta_manual_motivo_check CHECK (motivo IN ('PERDIDA', 'DANADA', 'SIN_PAPEL', 'SIN_BATERIA', 'SIN_KIT')),
              ADD CONSTRAINT etiqueta_manual_forma_check CHECK (forma IS NULL OR forma IN ('IMPRESA', 'STICKER_KIT'))
            SQL);
        DB::statement('CREATE UNIQUE INDEX etiqueta_manual_pendiente_unique ON etiqueta_manual (pieza_id) WHERE regularizada_en IS NULL');

        // Una pieza con el número escrito a mano no entra a una saca ni a un manifiesto.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION fn_bloquear_etiqueta_manual() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE v_codigo text;
            BEGIN
              IF NEW.pieza_id IS NOT NULL THEN
                SELECT codigo INTO v_codigo FROM pieza WHERE id = NEW.pieza_id AND etiqueta_estado = 'MANUAL';
                IF v_codigo IS NOT NULL THEN
                  RAISE EXCEPTION 'La pieza % tiene el número escrito a mano: pega su sticker antes de consolidarla', v_codigo USING ERRCODE = 'P0001';
                END IF;
              END IF;
              RETURN NEW;
            END $$;
            CREATE TRIGGER tg_contenedor_sin_etiqueta_manual BEFORE INSERT ON contenedor_pieza FOR EACH ROW EXECUTE FUNCTION fn_bloquear_etiqueta_manual();
            CREATE TRIGGER tg_manifiesto_sin_etiqueta_manual BEFORE INSERT ON manifiesto_item FOR EACH ROW EXECUTE FUNCTION fn_bloquear_etiqueta_manual();
            SQL);

        Schema::create('activo', function (Blueprint $table) {
            $table->id();
            $table->string('tipo', 10);
            $table->string('marca', 40)->nullable();
            $table->string('modelo', 60)->nullable();
            $table->string('serie', 60);
            $table->string('estado', 14)->default('DISPONIBLE');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('sucursal_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->boolean('es_repuesto')->default(false);
            $table->decimal('costo', 12, 2)->nullable();
            $table->date('comprado_en')->nullable();
            $table->text('notas')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['tipo', 'serie']);
        });
        DB::statement(<<<'SQL'
            ALTER TABLE activo
              ADD CONSTRAINT activo_tipo_check CHECK (tipo IN ('IMPRESORA', 'LECTOR', 'CELULAR', 'BALANZA', 'TABLETA')),
              ADD CONSTRAINT activo_estado_check CHECK (estado IN ('DISPONIBLE', 'ASIGNADO', 'EN_REPARACION', 'PERDIDO', 'BAJA')),
              ADD CONSTRAINT activo_asignado_check CHECK (estado <> 'ASIGNADO' OR user_id IS NOT NULL)
            SQL);

        Schema::create('activo_movimiento', function (Blueprint $table) {
            $table->id();
            $table->foreignId('activo_id')->constrained('activo')->cascadeOnDelete();
            $table->string('tipo', 12);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('observacion')->nullable();
            $table->foreignId('registrado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('ocurrido_en')->useCurrent();
            $table->index('activo_id');
        });
        DB::statement("ALTER TABLE activo_movimiento ADD CONSTRAINT activo_movimiento_tipo_check CHECK (tipo IN ('ALTA', 'ASIGNACION', 'DEVOLUCION', 'PERDIDA', 'REPARACION', 'BAJA'))");

        // MSG-22 "Solicitar impresora de repuesto": le llega al supervisor con la ubicación.
        Schema::create('solicitud_impresora', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users');
            $table->string('motivo', 12);
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            $table->string('estado', 10)->default('PENDIENTE');
            $table->foreignId('activo_id')->nullable()->constrained('activo')->nullOnDelete();
            $table->foreignId('atendida_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('atendida_en')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
        DB::statement("ALTER TABLE solicitud_impresora ADD CONSTRAINT solicitud_impresora_estado_check CHECK (estado IN ('PENDIENTE', 'ATENDIDA', 'CANCELADA'))");

        foreach (self::NUEVOS as $rol => $permisos) {
            $id = DB::table('rol')->where('codigo', $rol)->value('id');
            foreach ($id ? $permisos : [] as $p) {
                if (CatalogoPermisos::existe($p)) {
                    DB::table('rol_permiso')->insertOrIgnore(['rol_id' => $id, 'permiso' => $p]);
                }
            }
        }
    }

    public function down(): void
    {
        DB::table('rol_permiso')->whereIn('permiso', ['etiqueta.contingencia', 'etiquetas.regularizar'])->delete();
        Schema::dropIfExists('solicitud_impresora');
        Schema::dropIfExists('activo_movimiento');
        Schema::dropIfExists('activo');
        DB::unprepared('DROP TRIGGER IF EXISTS tg_contenedor_sin_etiqueta_manual ON contenedor_pieza; DROP TRIGGER IF EXISTS tg_manifiesto_sin_etiqueta_manual ON manifiesto_item; DROP FUNCTION IF EXISTS fn_bloquear_etiqueta_manual()');
        Schema::dropIfExists('etiqueta_manual');
        Schema::dropIfExists('etiqueta_uso');
        Schema::dropIfExists('rollo_etiquetas');
        Schema::dropIfExists('lote_etiquetas');
        DB::unprepared('DROP TRIGGER IF EXISTS tg_pieza_etiqueta_impresa ON pieza; DROP FUNCTION IF EXISTS fn_pieza_etiqueta_impresa()');
        Schema::table('pieza', function (Blueprint $table) {
            $table->dropColumn(['etiqueta_estado', 'etiqueta_codigo']);
        });
    }
};
