<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Control de versión de las apps móviles (NexsolCargo Messenger): la versión con la que el usuario
 * entró por última vez y cuándo se anotó (login y EnsureVersionApp). Para saber quién sigue con una
 * versión vieja.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('version_app', 20)->nullable()->after('last_login_at');
            $table->timestamp('version_app_en')->nullable()->after('version_app');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['version_app', 'version_app_en']);
        });
    }
};
