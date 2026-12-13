<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Repères des plans : symbole retourné en miroir (gauche ↔ droite), avant la rotation ; les codes restent lisibles. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plan_markers', function (Blueprint $table) {
            $table->boolean('mirrored')->default(false)->after('rotation');
        });
    }

    public function down(): void
    {
        Schema::table('plan_markers', fn (Blueprint $table) => $table->dropColumn('mirrored'));
    }
};
