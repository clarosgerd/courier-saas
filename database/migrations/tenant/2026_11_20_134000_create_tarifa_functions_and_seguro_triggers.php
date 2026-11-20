<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Fase 3 -- `fn_peso_tarifable()` (sección 6.2 del .sql: mayor entre peso real
 * y volumétrico, redondeado al 0,5 kg superior) y los 2 triggers de seguro
 * que quedaron sin migrar en la fase 2 porque dependían de `servicio`
 * (`fn_guia_valida_seguro`/`fn_valida_seguro_electronico`, sección 8).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION fn_peso_tarifable(
              p_peso_real numeric, p_largo numeric, p_ancho numeric, p_alto numeric,
              p_factor numeric DEFAULT 5000) RETURNS numeric
            LANGUAGE sql IMMUTABLE AS $$
              SELECT round(ceil(2 * greatest(coalesce(p_peso_real, 0),
                                 coalesce(p_largo * p_ancho * p_alto / NULLIF(p_factor, 0), 0))) / 2, 2)
            $$;
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION fn_guia_valida_seguro() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE v_admite boolean;
            BEGIN
              SELECT admite_seguro INTO v_admite FROM servicio WHERE id = NEW.servicio_id;
              IF NEW.asegurado AND v_admite IS NOT NULL AND NOT v_admite THEN
                RAISE EXCEPTION 'El servicio de la guía % no admite seguro', NEW.numero;
              END IF;
              IF NOT NEW.asegurado AND NEW.importe_seguro <> 0 THEN
                RAISE EXCEPTION 'La guía % no está asegurada; importe_seguro debe ser 0', NEW.numero;
              END IF;
              IF NEW.asegurado AND NEW.valor_declarado <= 0 THEN
                RAISE EXCEPTION 'Un envío asegurado exige valor declarado (guía %)', NEW.numero;
              END IF;
              RETURN NEW;
            END $$;

            CREATE TRIGGER tg_guia_valida_seguro BEFORE INSERT OR UPDATE OF servicio_id, asegurado, importe_seguro, valor_declarado
              ON guia FOR EACH ROW EXECUTE FUNCTION fn_guia_valida_seguro();
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION fn_valida_seguro_electronico() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE s record; v_total numeric; v_guia uuid;
            BEGIN
              v_guia := CASE TG_TABLE_NAME WHEN 'guia_seguro' THEN NEW.guia_id ELSE coalesce(NEW.guia_id, OLD.guia_id) END;
              SELECT * INTO s FROM guia_seguro WHERE guia_id = v_guia;
              IF s IS NULL OR s.categoria <> 'ELECTRONICO' THEN RETURN NULL; END IF;
              SELECT coalesce(sum(valor_total), 0) INTO v_total FROM guia_seguro_item WHERE guia_id = v_guia;
              IF v_total = 0 THEN
                RAISE EXCEPTION 'El seguro de electrónicos necesita el detalle de cada artículo (modelo, serie, estado, cantidad, valor)';
              END IF;
              IF v_total <> s.valor_asegurado THEN
                RAISE EXCEPTION 'La suma de los artículos (Bs %) no coincide con el valor asegurado (Bs %)', v_total, s.valor_asegurado;
              END IF;
              RETURN NULL;
            END $$;

            CREATE CONSTRAINT TRIGGER tg_seguro_electronico AFTER INSERT OR UPDATE ON guia_seguro
              DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION fn_valida_seguro_electronico();
            CREATE CONSTRAINT TRIGGER tg_seguro_electronico_item AFTER INSERT OR UPDATE OR DELETE ON guia_seguro_item
              DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION fn_valida_seguro_electronico();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS tg_seguro_electronico_item ON guia_seguro_item');
        DB::unprepared('DROP TRIGGER IF EXISTS tg_seguro_electronico ON guia_seguro');
        DB::unprepared('DROP FUNCTION IF EXISTS fn_valida_seguro_electronico');
        DB::unprepared('DROP TRIGGER IF EXISTS tg_guia_valida_seguro ON guia');
        DB::unprepared('DROP FUNCTION IF EXISTS fn_guia_valida_seguro');
        DB::unprepared('DROP FUNCTION IF EXISTS fn_peso_tarifable');
    }
};
