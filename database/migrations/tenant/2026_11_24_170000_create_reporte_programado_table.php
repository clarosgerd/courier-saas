<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * StageADMIN · ADM-17 "programar envío por correo": un reporte con sus filtros, formato y
 * destinatarios, que el comando `reportes:enviar-programados` (diario) manda con el período que
 * corresponde a la frecuencia: DIARIA = ayer, SEMANAL = semana anterior (lun–dom), MENSUAL = mes
 * anterior. `dia` = día de la semana (1–7, SEMANAL) o del mes (1–28, MENSUAL) en que se envía.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reporte_programado', function (Blueprint $table) {
            $table->id();
            $table->string('reporte', 40);
            $table->jsonb('filtros')->nullable();
            $table->enum('formato', ['xlsx', 'pdf'])->default('xlsx');
            $table->enum('frecuencia', ['DIARIA', 'SEMANAL', 'MENSUAL']);
            $table->smallInteger('dia')->nullable();
            $table->jsonb('destinatarios');
            $table->boolean('activo')->default(true);
            $table->timestampTz('ultimo_envio_en')->nullable();
            $table->text('ultimo_error')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
        DB::statement("ALTER TABLE reporte_programado ADD CONSTRAINT reporte_programado_dia_check CHECK (
            (frecuencia = 'DIARIA' AND dia IS NULL) OR (frecuencia = 'SEMANAL' AND dia BETWEEN 1 AND 7) OR (frecuencia = 'MENSUAL' AND dia BETWEEN 1 AND 28))");
    }

    public function down(): void
    {
        Schema::dropIfExists('reporte_programado');
    }
};
