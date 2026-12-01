<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fundamentos del modelo v14 (especificación v2).
 *
 * - `tipo_envio`: sobre (aéreo), caja aérea y caja terrestre. Cada pieza tiene su tipo de envío y su
 *   categoría de contenido; la guía toma el modo de transporte de sus piezas y no mezcla aéreo y
 *   terrestre (los mal confeccionados se observan y se dividen).
 * - `categoria_contenido` completa (embalaje, declaración, foto en el recojo, seguro, peso mínimo de
 *   PESADO, plazo máximo del refrigerado por tierra, largo máximo del frágil por avión, custodia) y
 *   `categoria_contenido_empresa` con los ajustes de cada empresa.
 * - `tipo_carga.prohibida_total` (inflamables, explosivos: no se transportan).
 * - Sucursal: modo de operación (completo o simplificado) y escalamiento a recepción física.
 * - `fn_pieza_valida_modo`: las reglas de transporte de cada pieza, como en el modelo v14.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tipo_envio', function (Blueprint $table) {
            $table->string('codigo', 16)->primary();
            $table->string('descripcion', 60);
            $table->enum('modo_transporte', ['AEREO', 'TERRESTRE']);
            $table->boolean('requiere_dimensiones')->default(true);
            $table->decimal('peso_maximo_kg', 10, 2)->nullable();
            $table->boolean('activo')->default(true);
        });
        DB::table('tipo_envio')->insert([
            ['codigo' => 'SOBRE', 'descripcion' => 'Sobre', 'modo_transporte' => 'AEREO', 'requiere_dimensiones' => false, 'peso_maximo_kg' => 1, 'activo' => true],
            ['codigo' => 'CAJA_AEREA', 'descripcion' => 'Caja aérea', 'modo_transporte' => 'AEREO', 'requiere_dimensiones' => true, 'peso_maximo_kg' => null, 'activo' => true],
            ['codigo' => 'CAJA_TERRESTRE', 'descripcion' => 'Caja terrestre', 'modo_transporte' => 'TERRESTRE', 'requiere_dimensiones' => true, 'peso_maximo_kg' => null, 'activo' => true],
        ]);

        Schema::table('categoria_contenido', function (Blueprint $table) {
            $table->boolean('requiere_embalaje_especial')->default(false);
            $table->boolean('requiere_declaracion')->default(false);
            $table->boolean('foto_obligatoria_recojo')->default(false);
            $table->string('categoria_seguro', 12)->default('GENERAL');
            $table->decimal('peso_minimo_kg', 10, 2)->nullable();
            $table->smallInteger('plazo_max_horas')->nullable();
            $table->decimal('largo_max_aereo_cm', 8, 1)->nullable();
            $table->smallInteger('custodia_max_dias')->nullable();
        });
        foreach ([
            'COMESTIBLE' => ['requiere_embalaje_especial' => true, 'custodia_max_dias' => 3],
            'REFRIGERADO' => ['requiere_embalaje_especial' => true, 'foto_obligatoria_recojo' => true, 'plazo_max_horas' => 24, 'custodia_max_dias' => 0],
            'ELECTRONICO' => ['foto_obligatoria_recojo' => true, 'categoria_seguro' => 'ELECTRONICO'],
            'PELIGROSO' => ['requiere_embalaje_especial' => true, 'requiere_declaracion' => true, 'foto_obligatoria_recojo' => true],
            'PESADO' => ['peso_minimo_kg' => 30],
            'FRAGIL' => ['requiere_embalaje_especial' => true, 'foto_obligatoria_recojo' => true, 'categoria_seguro' => 'FRAGIL', 'largo_max_aereo_cm' => 120],
            'ANIMAL_VIVO' => ['requiere_embalaje_especial' => true, 'requiere_declaracion' => true, 'foto_obligatoria_recojo' => true, 'custodia_max_dias' => 0],
        ] as $codigo => $valores) {
            DB::table('categoria_contenido')->where('codigo', $codigo)->update($valores);
        }

        Schema::create('categoria_contenido_empresa', function (Blueprint $table) {
            $table->string('categoria', 12)->primary();
            $table->foreign('categoria')->references('codigo')->on('categoria_contenido');
            $table->boolean('aceptada')->nullable();
            $table->boolean('admite_aereo')->nullable();
            $table->boolean('admite_terrestre')->nullable();
            $table->decimal('peso_minimo_kg', 10, 2)->nullable();
            $table->smallInteger('plazo_max_horas')->nullable();
            $table->decimal('largo_max_aereo_cm', 8, 1)->nullable();
            $table->smallInteger('custodia_max_dias')->nullable();
            $table->text('notas')->nullable();
            $table->timestamps();
        });

        Schema::table('tipo_carga', fn (Blueprint $table) => $table->boolean('prohibida_total')->default(false));
        DB::table('tipo_carga')->where('codigo', 'PELIG')->update(['prohibida_total' => false]);
        DB::table('tipo_carga')->insertOrIgnore([
            ['codigo' => 'INFLAM', 'descripcion' => 'Líquidos inflamables', 'restringida' => true, 'prohibida_aerea' => true, 'prohibida_total' => true],
            ['codigo' => 'EXPLOS', 'descripcion' => 'Explosivos y pirotecnia', 'restringida' => true, 'prohibida_aerea' => true, 'prohibida_total' => true],
        ]);

        Schema::table('pieza', function (Blueprint $table) {
            $table->string('tipo_envio', 16)->nullable();
            $table->foreign('tipo_envio')->references('codigo')->on('tipo_envio');
            $table->string('categoria', 12)->default('NORMAL');
            $table->foreign('categoria')->references('codigo')->on('categoria_contenido');
            $table->string('tipo_carga', 10)->nullable();
            $table->foreign('tipo_carga')->references('codigo')->on('tipo_carga');
        });
        Schema::table('guia', fn (Blueprint $table) => $table->enum('modo_transporte', ['AEREO', 'TERRESTRE'])->nullable());

        Schema::table('branches', function (Blueprint $table) {
            $table->enum('modo_operacion', ['COMPLETO', 'SIMPLIFICADO'])->default('COMPLETO');
            /** Escalamiento automático: hasta esta fecha la recepción tiene que ser física. */
            $table->date('recepcion_fisica_hasta')->nullable();
            $table->text('motivo_escalamiento')->nullable();
        });

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION fn_pieza_valida_modo() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE v_modo text; v_otro text; tc record; c record; ct record;
                    v_umbral numeric; v_largo numeric; v_horas int; v_horas_serv int;
                    v_solo_tierra boolean := false; v_articulo text;
            BEGIN
              IF NEW.tipo_carga IS NOT NULL THEN
                SELECT * INTO tc FROM tipo_carga WHERE codigo = NEW.tipo_carga;
                IF tc.prohibida_total THEN
                  RAISE EXCEPTION 'No transportamos %', lower(tc.descripcion);
                END IF;
                v_solo_tierra := tc.prohibida_aerea;
                v_articulo := lower(tc.descripcion);
                IF tc.prohibida_aerea AND NEW.categoria IN ('NORMAL','ELECTRONICO') THEN
                  NEW.categoria := 'PELIGROSO';
                END IF;
              END IF;

              SELECT coalesce(ce.peso_minimo_kg, c2.peso_minimo_kg) INTO v_umbral
              FROM categoria_contenido c2 LEFT JOIN categoria_contenido_empresa ce ON ce.categoria = c2.codigo
              WHERE c2.codigo = 'PESADO';
              IF NEW.categoria = 'NORMAL' AND v_umbral IS NOT NULL AND NEW.peso_kg >= v_umbral THEN
                NEW.categoria := 'PESADO';
              END IF;

              SELECT * INTO c  FROM categoria_contenido WHERE codigo = NEW.categoria;
              SELECT * INTO ct FROM categoria_contenido_empresa WHERE categoria = NEW.categoria;
              IF NOT coalesce(ct.aceptada, c.aceptada_por_defecto) THEN
                RAISE EXCEPTION 'La empresa no acepta envíos de la categoría %', lower(c.descripcion);
              END IF;

              IF NEW.tipo_envio IS NULL THEN RETURN NEW; END IF;
              SELECT modo_transporte INTO v_modo FROM tipo_envio WHERE codigo = NEW.tipo_envio;

              IF v_modo = 'AEREO' AND v_solo_tierra THEN
                RAISE EXCEPTION 'La pieza % contiene % y solo puede viajar por tierra', NEW.nro_pieza, v_articulo;
              END IF;
              IF NEW.tipo_envio = 'SOBRE' AND NEW.categoria <> 'NORMAL' THEN
                RAISE EXCEPTION 'Un sobre solo lleva documentos; la pieza % es de categoría %', NEW.nro_pieza, lower(c.descripcion);
              END IF;
              IF v_modo = 'AEREO' AND NOT coalesce(ct.admite_aereo, c.admite_aereo) THEN
                RAISE EXCEPTION 'La pieza % es de categoría % y solo puede viajar por tierra', NEW.nro_pieza, lower(c.descripcion);
              END IF;
              IF v_modo = 'TERRESTRE' AND NOT coalesce(ct.admite_terrestre, c.admite_terrestre) THEN
                RAISE EXCEPTION 'La pieza % es de categoría % y no puede viajar por tierra', NEW.nro_pieza, lower(c.descripcion);
              END IF;

              v_largo := coalesce(ct.largo_max_aereo_cm, c.largo_max_aereo_cm);
              IF v_modo = 'AEREO' AND v_largo IS NOT NULL AND greatest(NEW.largo_cm, NEW.ancho_cm, NEW.alto_cm) > v_largo THEN
                RAISE EXCEPTION 'La pieza % es de categoría % y mide más de % cm: solo puede viajar por tierra', NEW.nro_pieza, lower(c.descripcion), round(v_largo);
              END IF;

              v_horas := coalesce(ct.plazo_max_horas, c.plazo_max_horas);
              IF v_modo = 'TERRESTRE' AND v_horas IS NOT NULL THEN
                SELECT s.horas_compromiso INTO v_horas_serv FROM guia g JOIN servicio s ON s.id = g.servicio_id WHERE g.id = NEW.guia_id;
                IF v_horas_serv IS NULL OR v_horas_serv > v_horas THEN
                  RAISE EXCEPTION 'Un envío de categoría % por tierra exige un servicio de hasta % horas', lower(c.descripcion), v_horas;
                END IF;
              END IF;

              SELECT te.modo_transporte INTO v_otro
              FROM pieza p JOIN tipo_envio te ON te.codigo = p.tipo_envio
              WHERE p.guia_id = NEW.guia_id AND p.id <> NEW.id AND te.modo_transporte <> v_modo
              LIMIT 1;
              IF v_otro IS NOT NULL THEN
                RAISE EXCEPTION 'La guía no puede mezclar envíos % y %; divídela en dos guías', lower(v_modo), lower(v_otro);
              END IF;
              UPDATE guia SET modo_transporte = v_modo WHERE id = NEW.guia_id AND modo_transporte IS DISTINCT FROM v_modo;
              RETURN NEW;
            END $$;
        SQL);
        DB::unprepared('CREATE TRIGGER tg_pieza_valida_modo BEFORE INSERT OR UPDATE OF tipo_envio, tipo_carga, categoria, peso_kg, largo_cm, ancho_cm, alto_cm, guia_id ON pieza FOR EACH ROW EXECUTE FUNCTION fn_pieza_valida_modo()');
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS tg_pieza_valida_modo ON pieza');
        DB::unprepared('DROP FUNCTION IF EXISTS fn_pieza_valida_modo');
        Schema::table('branches', fn (Blueprint $table) => $table->dropColumn(['modo_operacion', 'recepcion_fisica_hasta', 'motivo_escalamiento']));
        Schema::table('guia', fn (Blueprint $table) => $table->dropColumn('modo_transporte'));
        Schema::table('pieza', function (Blueprint $table) {
            $table->dropForeign(['tipo_envio']);
            $table->dropForeign(['categoria']);
            $table->dropForeign(['tipo_carga']);
            $table->dropColumn(['tipo_envio', 'categoria', 'tipo_carga']);
        });
        DB::table('tipo_carga')->whereIn('codigo', ['INFLAM', 'EXPLOS'])->delete();
        Schema::table('tipo_carga', fn (Blueprint $table) => $table->dropColumn('prohibida_total'));
        Schema::dropIfExists('categoria_contenido_empresa');
        Schema::table('categoria_contenido', fn (Blueprint $table) => $table->dropColumn(['requiere_embalaje_especial', 'requiere_declaracion', 'foto_obligatoria_recojo',
            'categoria_seguro', 'peso_minimo_kg', 'plazo_max_horas', 'largo_max_aereo_cm', 'custodia_max_dias']));
        Schema::dropIfExists('tipo_envio');
    }
};
