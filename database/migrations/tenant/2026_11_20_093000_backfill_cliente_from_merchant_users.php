<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Fase 1 (cont.) -- a diferencia del retrofit de T62 (que no tenía datos
 * reales que migrar), esta vez SÍ hay un comercio real en el tenant demo
 * (`empresa-demo`, user id 17 "Tienda La Cosecha", role=merchant, con 1
 * shipment y 4 rates reales) -- verificado contra la BD real antes de
 * escribir esta migración. Se crea su `cliente` para no perder ese enlace.
 *
 * tipo_persona=CORPORATIVO porque conceptualmente un comercio es una empresa,
 * aunque hoy no se le pida NIT (no se migra el CHECK de documento/NIT, ver
 * migración anterior). canal_alta=ADMIN y estado=ACTIVO porque ya está
 * operando, no se dio de alta por el flujo web normal.
 *
 * shipments.merchant_id / rates.merchant_id NO se tocan todavía -- siguen
 * apuntando a users.id hasta la fase 2 (guía y pieza), cuando se reemplace
 * `Shipment` por `Guia`+`Pieza` y recién ahí se re-apunte a `cliente.id`.
 */
return new class extends Migration
{
    public function up(): void
    {
        $comerciantes = DB::table('users')->where('role', 'merchant')->get();

        foreach ($comerciantes as $user) {
            if (DB::table('cliente')->where('user_id', $user->id)->exists()) {
                continue;
            }

            DB::table('cliente')->insert([
                'user_id' => $user->id,
                'tipo_persona' => 'CORPORATIVO',
                'nombre' => $user->name,
                'razon_social' => $user->name,
                'email' => $user->email,
                'celular' => $user->phone,
                'estado' => 'ACTIVO',
                'canal_alta' => 'ADMIN',
                'aprobado_en' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('cliente')->whereNotNull('user_id')->where('canal_alta', 'ADMIN')->delete();
    }
};
