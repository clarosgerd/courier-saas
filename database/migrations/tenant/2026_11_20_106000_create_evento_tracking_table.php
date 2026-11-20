<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 2 -- `evento_tracking` (sección 9 del .sql), reemplazo de
 * `shipment_events`: "Todo es un evento... cada cambio de estado queda
 * registrado de forma inmutable" (principio de diseño #3 del documento
 * guía). A diferencia de `shipment_events` (que no tenía esa garantía), acá
 * SÍ se migran los 2 triggers reales del .sql -- es la única invariante de
 * negocio de esta fase que vale la pena hacer cumplir en la BD y no solo en
 * PHP, porque un UPDATE/DELETE directo (ej. por un admin con acceso a la BD)
 * tiene que ser imposible, no solo "no ofrecido por ningún endpoint".
 *
 * `usuario_id`/`personal_id`/`dispositivo_id` del .sql no se migran (RBAC
 * propio no migrado, ver fase 1) -- se reemplaza por `user_id` (`users`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('evento_tracking', function (Blueprint $table) {
            // Mismo fix que guia (ver su migración): ->primary() fluent se encola al
            // final, después del FK autoreferenciado de abajo (anula_evento_id).
            $table->uuid('id'); // sin default: se espera que lo genere quien lo crea (API o futuro celular offline)
            $table->primary('id');
            $table->foreignUuid('pieza_id')->constrained('pieza');
            $table->foreignUuid('guia_id')->constrained('guia');
            $table->char('estado', 3);
            $table->foreign('estado')->references('codigo')->on('estado_tracking');
            $table->timestampTz('ocurrido_en');
            $table->timestampTz('registrado_en')->useCurrent();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('sucursal_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->geography('punto', subtype: 'point', srid: 4326)->nullable();
            $table->jsonb('referencia')->nullable();
            $table->string('descripcion', 200)->nullable();
            $table->text('nota_interna')->nullable();
            $table->foreignUuid('anula_evento_id')->nullable()->constrained('evento_tracking')->nullOnDelete();

            $table->index(['pieza_id', 'ocurrido_en']);
            $table->index(['guia_id', 'ocurrido_en']);
        });

        // Inmutable: ni UPDATE ni DELETE, se corrige con otro evento que anula al anterior.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION fn_evento_tracking_inmutable() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
              RAISE EXCEPTION 'evento_tracking es inmutable; registre un evento que anule al anterior';
            END $$;

            CREATE TRIGGER tg_evento_tracking_inmutable BEFORE UPDATE OR DELETE ON evento_tracking
              FOR EACH ROW EXECUTE FUNCTION fn_evento_tracking_inmutable();
        SQL);

        // Cada evento (que no anule a otro) actualiza el estado actual de su pieza.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION fn_evento_tracking_actualiza_pieza() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
              IF NEW.anula_evento_id IS NULL THEN
                UPDATE pieza SET estado = NEW.estado, updated_at = now() WHERE id = NEW.pieza_id;
              END IF;
              RETURN NEW;
            END $$;

            CREATE TRIGGER tg_evento_tracking_actualiza_pieza AFTER INSERT ON evento_tracking
              FOR EACH ROW EXECUTE FUNCTION fn_evento_tracking_actualiza_pieza();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS tg_evento_tracking_actualiza_pieza ON evento_tracking');
        DB::unprepared('DROP FUNCTION IF EXISTS fn_evento_tracking_actualiza_pieza');
        DB::unprepared('DROP TRIGGER IF EXISTS tg_evento_tracking_inmutable ON evento_tracking');
        DB::unprepared('DROP FUNCTION IF EXISTS fn_evento_tracking_inmutable');
        Schema::dropIfExists('evento_tracking');
    }
};
