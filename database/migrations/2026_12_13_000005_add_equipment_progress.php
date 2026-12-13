<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Avancement calculé depuis l'état des équipements : réglage par système installé (activé par défaut)
 * et origine des relevés (null : saisi à la main, « equipment » : calculé).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('installed_systems', function (Blueprint $table) {
            $table->boolean('auto_progress')->default(true)->after('progress');
        });
        Schema::table('system_progress', function (Blueprint $table) {
            $table->string('source', 20)->nullable()->after('note');
        });
    }

    public function down(): void
    {
        Schema::table('system_progress', fn (Blueprint $table) => $table->dropColumn('source'));
        Schema::table('installed_systems', fn (Blueprint $table) => $table->dropColumn('auto_progress'));
    }
};
