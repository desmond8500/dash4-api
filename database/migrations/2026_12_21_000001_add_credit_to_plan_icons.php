<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Crédit d'une icône sous licence (auteur, source : « Freepik — Flaticon »), affiché dans les crédits des applications. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plan_icons', function (Blueprint $table) {
            $table->string('credit', 200)->nullable()->after('tintable');
        });
    }

    public function down(): void
    {
        Schema::table('plan_icons', function (Blueprint $table) {
            $table->dropColumn('credit');
        });
    }
};
