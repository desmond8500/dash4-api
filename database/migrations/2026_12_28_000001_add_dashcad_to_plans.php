<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plans DashCAD (28/12/2026) : `kind` = « cad », le fichier est le projet DashCAD (.dashcad, JSON).
 * `revision` augmente à chaque enregistrement : un enregistrement fait sur une version dépassée est refusé
 * (web) ou gardé en copie (mobile hors ligne), jamais écrasé sans le savoir.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->unsignedInteger('revision')->default(0)->after('size');
            // Création depuis le mobile : contre les doublons
            $table->uuid('client_uuid')->nullable()->unique()->after('id');
        });
    }

    public function down(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->dropUnique(['client_uuid']);
            $table->dropColumn(['revision', 'client_uuid']);
        });
    }
};
