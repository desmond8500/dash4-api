<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stock d'occasion : chaque article a une quantité neuve (`quantity`) et une quantité d'occasion
 * (`used_quantity`) ; chaque mouvement et chaque ligne de bordereau dit de quel stock il s'agit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('articles', function (Blueprint $table) {
            $table->decimal('used_quantity', 12, 2)->default(0)->after('quantity');
        });
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->string('condition', 10)->default('new')->after('type');
        });
        Schema::table('delivery_note_lines', function (Blueprint $table) {
            $table->string('condition', 10)->default('new')->after('quantity');
        });
    }

    public function down(): void
    {
        Schema::table('delivery_note_lines', fn (Blueprint $table) => $table->dropColumn('condition'));
        Schema::table('stock_movements', fn (Blueprint $table) => $table->dropColumn('condition'));
        Schema::table('articles', fn (Blueprint $table) => $table->dropColumn('used_quantity'));
    }
};
