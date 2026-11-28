<?php

use App\Support\Permisos\CatalogoPermisos;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * StageMESSENGER · MSG-17 Avisos y puntaje (F2): los comunicados de la empresa a los mensajeros (de toda
 * la empresa o de una sucursal) con la marca de leído de cada uno. Permiso `avisos.ver` para el
 * mensajero; publicar comunicados (`comunicado.gestionar`) queda para el admin.
 */
return new class extends Migration
{
    private const NUEVOS = ['mensajero' => ['avisos.ver']];

    public function up(): void
    {
        Schema::create('comunicado', function (Blueprint $table) {
            $table->id();
            $table->string('titulo', 150);
            $table->text('cuerpo');
            $table->foreignId('sucursal_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->boolean('importante')->default(false);
            $table->timestampTz('publicado_en');
            $table->date('vigente_hasta')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
        });
        Schema::create('comunicado_lectura', function (Blueprint $table) {
            $table->foreignId('comunicado_id')->constrained('comunicado')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestampTz('leido_en');
            $table->primary(['comunicado_id', 'user_id']);
        });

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
        DB::table('rol_permiso')->where('permiso', 'avisos.ver')->delete();
        Schema::dropIfExists('comunicado_lectura');
        Schema::dropIfExists('comunicado');
    }
};
