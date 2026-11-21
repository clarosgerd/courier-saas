<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Cutover de ManifestController/SettlementController (decisión del usuario:
 * cutover completo de manifiesto, Settlement se queda como está) -- agrega
 * 'DESPACHO' al CHECK de `rango_numeracion.tipo` para que `Despacho::numero`
 * se pueda auto-generar igual que `Guia::numero` (`RangoNumeracion::
 * reservarNumero()`, ya existente desde la fase 2). `MANIFIESTO` ya estaba
 * en el CHECK desde la fase 2, sin que nada lo usara todavía.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE rango_numeracion DROP CONSTRAINT rango_numeracion_tipo_check');
        DB::statement("ALTER TABLE rango_numeracion ADD CONSTRAINT rango_numeracion_tipo_check CHECK (tipo::text = ANY (ARRAY['GUIA','AWB','CONTENEDOR','MANIFIESTO','DESPACHO']::text[]))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE rango_numeracion DROP CONSTRAINT rango_numeracion_tipo_check');
        DB::statement("ALTER TABLE rango_numeracion ADD CONSTRAINT rango_numeracion_tipo_check CHECK (tipo::text = ANY (ARRAY['GUIA','AWB','CONTENEDOR','MANIFIESTO']::text[]))");
    }
};
