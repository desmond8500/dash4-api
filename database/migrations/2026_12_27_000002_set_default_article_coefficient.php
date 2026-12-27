<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Coefficient par défaut des nouveaux articles : 1,2 (27/12/2026). Les articles existants gardent le leur. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('articles', function (Blueprint $table) {
            $table->decimal('coefficient', 8, 4)->default(1.2)->change();
        });
    }

    public function down(): void
    {
        Schema::table('articles', function (Blueprint $table) {
            $table->decimal('coefficient', 8, 4)->default(1)->change();
        });
    }
};
