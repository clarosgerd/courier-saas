<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * StageADMIN · ADM-25 Identidad de marca y ADM-22 Sitio web (modelo v14).
 *
 * - `marca_version`: la marca de la empresa (fuente única para StageWEB, StageCLI, WhatsApp, consola,
 *   app del mensajero, documentos y correos) con borrador, versión publicada e historial; "Restaurar
 *   marca anterior" vuelve a publicar una versión vieja. Los colores de estado no se personalizan.
 * - `sitio_web` (una fila): título, eslogan, contacto, redes, portada, SEO, dominio propio con su
 *   verificación por DNS y si está publicado. `pagina_web` (Nosotros, Términos, Privacidad,
 *   Artículos prohibidos, Cómo embalar, otras), `banner_web` y `pregunta_frecuente`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marca_version', function (Blueprint $table) {
            $table->id();
            $table->enum('estado', ['BORRADOR', 'PUBLICADA', 'ARCHIVADA']);
            /** nombre_comercial, eslogan, anio_fundacion, historia, logos, colores, tipografía, estilo de bordes. */
            $table->jsonb('datos');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('publicada_en')->nullable();
            $table->foreignId('publicada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->index('estado');
        });

        Schema::create('sitio_web', function (Blueprint $table) {
            $table->id();
            $table->string('dominio_propio', 120)->nullable()->unique();
            $table->enum('dominio_estado', ['PENDIENTE', 'VERIFICADO'])->nullable();
            /** Valor del registro TXT `_stagecargo.{dominio}` que prueba que el dominio es de la empresa. */
            $table->string('dominio_token', 40)->nullable();
            $table->timestampTz('dominio_verificado_en')->nullable();
            $table->string('titulo', 120);
            $table->string('eslogan', 200)->nullable();
            $table->string('telefono', 20)->nullable();
            $table->string('whatsapp', 20)->nullable();
            $table->string('email_contacto', 150)->nullable();
            $table->text('direccion')->nullable();
            /** {"facebook","instagram","tiktok","linkedin"} */
            $table->jsonb('redes')->default('{}');
            /** {"titulo","subtitulo","imagen_url","accesos":[...],"secciones":[...]} */
            $table->jsonb('portada')->default('{}');
            /** {"descripcion","palabras","imagen_compartir"} */
            $table->jsonb('seo')->default('{}');
            $table->boolean('publicado')->default(false);
            $table->timestampTz('updated_at')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::create('pagina_web', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 60)->unique();
            $table->enum('tipo', ['NOSOTROS', 'TERMINOS', 'PRIVACIDAD', 'PROHIBIDOS', 'EMBALAJE', 'OTRA'])->default('OTRA');
            $table->string('titulo', 120);
            /** Markdown. */
            $table->text('contenido');
            $table->boolean('en_menu')->default(false);
            $table->boolean('en_pie')->default(true);
            $table->smallInteger('orden')->default(0);
            $table->boolean('publicada')->default(false);
            $table->timestampTz('updated_at')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
        });
        $ahora = now()->format('Y-m-d H:i:s');
        DB::table('pagina_web')->insert([
            ['slug' => 'nosotros', 'tipo' => 'NOSOTROS', 'titulo' => 'Nosotros', 'contenido' => '', 'en_menu' => true, 'en_pie' => true, 'orden' => 1, 'publicada' => false, 'updated_at' => $ahora],
            ['slug' => 'terminos', 'tipo' => 'TERMINOS', 'titulo' => 'Términos y condiciones', 'contenido' => '', 'en_menu' => false, 'en_pie' => true, 'orden' => 2, 'publicada' => false, 'updated_at' => $ahora],
            ['slug' => 'privacidad', 'tipo' => 'PRIVACIDAD', 'titulo' => 'Política de privacidad', 'contenido' => '', 'en_menu' => false, 'en_pie' => true, 'orden' => 3, 'publicada' => false, 'updated_at' => $ahora],
            ['slug' => 'articulos-prohibidos', 'tipo' => 'PROHIBIDOS', 'titulo' => 'Artículos prohibidos', 'contenido' => '', 'en_menu' => false, 'en_pie' => true, 'orden' => 4, 'publicada' => false, 'updated_at' => $ahora],
            ['slug' => 'como-embalar', 'tipo' => 'EMBALAJE', 'titulo' => 'Cómo embalar', 'contenido' => '', 'en_menu' => false, 'en_pie' => true, 'orden' => 5, 'publicada' => false, 'updated_at' => $ahora],
        ]);

        Schema::create('banner_web', function (Blueprint $table) {
            $table->id();
            $table->string('titulo', 120);
            $table->string('texto', 250)->nullable();
            $table->string('imagen_url');
            $table->string('boton_texto', 40)->nullable();
            $table->string('boton_enlace')->nullable();
            $table->date('vigente_desde');
            $table->date('vigente_hasta')->nullable();
            $table->smallInteger('orden')->default(0);
            $table->boolean('activo')->default(true);
        });

        Schema::create('pregunta_frecuente', function (Blueprint $table) {
            $table->id();
            /** Envíos, Rastreo, Pagos, Seguro, Recojos, Cuenta. */
            $table->string('categoria', 40);
            $table->string('pregunta', 250);
            $table->text('respuesta');
            $table->smallInteger('orden')->default(0);
            $table->boolean('activa')->default(true);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pregunta_frecuente');
        Schema::dropIfExists('banner_web');
        Schema::dropIfExists('pagina_web');
        Schema::dropIfExists('sitio_web');
        Schema::dropIfExists('marca_version');
    }
};
