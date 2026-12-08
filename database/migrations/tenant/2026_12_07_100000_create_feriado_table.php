<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Feriados de la empresa: nacionales (`departamento` NULL) o de un departamento (aniversario
 * departamental: solo cuenta para las ciudades de ese departamento). Los carga la empresa en
 * StageADMIN, a mano o importando los de un año (`App\Support\Calendario\FeriadosBolivia`).
 *
 * Los usan los cálculos de días hábiles (`App\Support\Calendario\Calendario`): fecha estimada de
 * entrega, fechas que puede elegir el destinatario y la generación de recojos programados, que no
 * arma recojos en un feriado de la ciudad de la dirección (`fn_es_feriado`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('feriado', function (Blueprint $table) {
            $table->id();
            $table->date('fecha');
            $table->string('nombre', 80);
            $table->string('departamento', 60)->nullable();
            $table->boolean('importado')->default(false);
            $table->timestamps();
        });
        DB::statement("CREATE UNIQUE INDEX feriado_fecha_departamento_unico ON feriado (fecha, coalesce(departamento, ''))");

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION fn_es_feriado(p_fecha date, p_departamento text) RETURNS boolean
            LANGUAGE sql STABLE AS $$
                SELECT EXISTS (SELECT 1 FROM feriado f
                               WHERE f.fecha = p_fecha AND (f.departamento IS NULL OR f.departamento = p_departamento))
            $$;
        SQL);

        DB::unprepared($this->generarRecojos(true));
    }

    public function down(): void
    {
        DB::unprepared($this->generarRecojos(false));
        DB::unprepared('DROP FUNCTION IF EXISTS fn_es_feriado(date, text)');
        Schema::dropIfExists('feriado');
    }

    /** `fn_generar_recojos_programados` igual que antes; con feriados, no arma recojos en un feriado de la ciudad de la dirección. */
    private function generarRecojos(bool $conFeriados): string
    {
        $feriado = $conFeriados
            ? "AND NOT fn_es_feriado(p_fecha, (SELECT c.departamento FROM ciudad c WHERE c.id = d.ciudad_id))\n"
            : '';

        return <<<SQL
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
                     (p_fecha + w.hora_desde) AT TIME ZONE 'America/La_Paz',
                     (p_fecha + w.hora_hasta) AT TIME ZONE 'America/La_Paz',
                     'PROGRAMADO', w.id, w.user_id,
                     CASE WHEN w.user_id IS NULL THEN 'PUBLICADA' ELSE 'ASIGNADA' END
              FROM ventana_recojo w
              JOIN direccion d ON d.id = w.direccion_id
              WHERE w.tipo = 'FIJO' AND w.activa AND d.deleted_at IS NULL
                AND p_fecha BETWEEN w.vigente_desde AND coalesce(w.vigente_hasta, 'infinity'::date)
                AND extract(isodow FROM p_fecha)::smallint = ANY (w.dias_semana)
                {$feriado}                AND NOT EXISTS (SELECT 1 FROM solicitud_recojo r
                                WHERE r.ventana_recojo_id = w.id
                                  AND (r.ventana_desde AT TIME ZONE 'America/La_Paz')::date = p_fecha);
              GET DIAGNOSTICS n = ROW_COUNT;
              RETURN n;
            END \$\$;
        SQL;
    }
};
