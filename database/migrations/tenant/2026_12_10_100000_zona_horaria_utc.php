<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * La sesión de Postgres pasa a UTC (`config/database.php`), igual que PHP. Hasta ahora la sesión
 * quedaba en America/La_Paz y PHP en UTC: los dígitos que escribía PHP se guardaban como hora de
 * La Paz y las funciones SQL usaban `AT TIME ZONE 'America/La_Paz'` para recuperarlos.
 *
 * - Las columnas `timestamptz` se re-etiquetan conservando los dígitos que ya leía la aplicación
 *   (de "hora de La Paz" a "hora UTC"), así nada cambia de valor a la vista.
 * - Las funciones que leen las ventanas de recojo (hora de pared) usan `AT TIME ZONE 'UTC'`.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->reetiquetar('America/La_Paz', 'UTC');
        $this->funciones('UTC');
    }

    public function down(): void
    {
        $this->reetiquetar('UTC', 'America/La_Paz');
        $this->funciones('America/La_Paz');
    }

    /** Conserva los dígitos de cada `timestamptz` cambiando la zona en la que se interpretan. */
    private function reetiquetar(string $de, string $a): void
    {
        $columnas = DB::select("SELECT table_name, column_name FROM information_schema.columns
                                WHERE table_schema = current_schema() AND data_type = 'timestamp with time zone'
                                  AND table_name IN (SELECT table_name FROM information_schema.tables
                                                     WHERE table_schema = current_schema() AND table_type = 'BASE TABLE')
                                ORDER BY table_name, column_name");

        foreach (collect($columnas)->groupBy('table_name') as $tabla => $cols) {
            $sets = $cols->map(fn ($c) => sprintf('"%1$s" = ("%1$s" AT TIME ZONE \'%2$s\') AT TIME ZONE \'%3$s\'', $c->column_name, $de, $a));
            $where = $cols->map(fn ($c) => sprintf('"%s" IS NOT NULL', $c->column_name));
            // Sin disparadores: re-etiquetar no es un cambio de negocio (validaciones de ventana, auditoría, updated_at).
            DB::statement(sprintf('ALTER TABLE "%s" DISABLE TRIGGER USER', $tabla));
            DB::statement(sprintf('UPDATE "%s" SET %s WHERE %s', $tabla, $sets->implode(', '), $where->implode(' OR ')));
            DB::statement(sprintf('ALTER TABLE "%s" ENABLE TRIGGER USER', $tabla));
        }
    }

    private function funciones(string $zona): void
    {
        DB::unprepared(<<<SQL
            CREATE OR REPLACE FUNCTION fn_valida_ventana_recojo() RETURNS trigger
            LANGUAGE plpgsql AS \$\$
            DECLARE
              v_desde timestamp := NEW.ventana_desde AT TIME ZONE '{$zona}';
              v_hasta timestamp := NEW.ventana_hasta AT TIME ZONE '{$zona}';
              v_id    bigint;
            BEGIN
              IF NOT EXISTS (SELECT 1 FROM direccion d WHERE d.id = NEW.direccion_id AND d.sirve_recojo AND d.deleted_at IS NULL) THEN
                RAISE EXCEPTION 'La dirección elegida no está habilitada para recojos';
              END IF;
              IF NEW.fuera_ventana_autorizado_por IS NOT NULL THEN
                RETURN NEW;
              END IF;
              IF NOT EXISTS (SELECT 1 FROM ventana_recojo w
                             WHERE w.cliente_id = NEW.cliente_id AND w.activa
                               AND v_desde::date BETWEEN w.vigente_desde AND coalesce(w.vigente_hasta, 'infinity'::date)) THEN
                RETURN NEW;
              END IF;
              SELECT w.id INTO v_id
              FROM ventana_recojo w
              WHERE w.cliente_id = NEW.cliente_id AND w.activa
                AND (w.direccion_id IS NULL OR w.direccion_id = NEW.direccion_id)
                AND v_desde::date BETWEEN w.vigente_desde AND coalesce(w.vigente_hasta, 'infinity'::date)
                AND extract(isodow FROM v_desde)::smallint = ANY (w.dias_semana)
                AND v_desde::date = v_hasta::date
                AND v_desde::time >= w.hora_desde AND v_hasta::time <= w.hora_hasta
              ORDER BY w.direccion_id NULLS LAST
              LIMIT 1;
              IF v_id IS NULL THEN
                RAISE EXCEPTION 'El horario pedido está fuera de las ventanas de recojo asignadas al cliente';
              END IF;
              NEW.ventana_recojo_id := v_id;
              RETURN NEW;
            END \$\$;

            CREATE OR REPLACE FUNCTION fn_generar_recojos_programados(p_fecha date) RETURNS integer
            LANGUAGE plpgsql AS \$\$
            DECLARE n integer;
            BEGIN
              INSERT INTO solicitud_recojo (cliente_id, direccion_id, sucursal_id, ventana_desde, ventana_hasta,
                                            origen, ventana_recojo_id, aceptada_por, estado)
              SELECT w.cliente_id, w.direccion_id,
                     coalesce(
                       (SELECT b.id FROM branches b WHERE b.ciudad_id = d.ciudad_id ORDER BY b.tipo = 'OFICINA' DESC LIMIT 1),
                       (SELECT b.id FROM branches b ORDER BY b.id LIMIT 1)
                     ),
                     (p_fecha + w.hora_desde) AT TIME ZONE '{$zona}',
                     (p_fecha + w.hora_hasta) AT TIME ZONE '{$zona}',
                     'PROGRAMADO', w.id, w.user_id,
                     CASE WHEN w.user_id IS NULL THEN 'PUBLICADA' ELSE 'ASIGNADA' END
              FROM ventana_recojo w
              JOIN direccion d ON d.id = w.direccion_id
              WHERE w.tipo = 'FIJO' AND w.activa AND d.deleted_at IS NULL
                AND p_fecha BETWEEN w.vigente_desde AND coalesce(w.vigente_hasta, 'infinity'::date)
                AND extract(isodow FROM p_fecha)::smallint = ANY (w.dias_semana)
                AND NOT fn_es_feriado(p_fecha, (SELECT c.departamento FROM ciudad c WHERE c.id = d.ciudad_id))
                AND NOT EXISTS (SELECT 1 FROM solicitud_recojo r
                                WHERE r.ventana_recojo_id = w.id
                                  AND (r.ventana_desde AT TIME ZONE '{$zona}')::date = p_fecha);
              GET DIAGNOSTICS n = ROW_COUNT;
              RETURN n;
            END \$\$;
        SQL);
    }
};
