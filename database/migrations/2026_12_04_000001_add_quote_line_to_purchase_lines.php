<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Ligne d'achat commandée depuis une ligne de devis : quantités déjà commandées par ligne du devis. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_lines', function (Blueprint $table) {
            $table->foreignId('quote_line_id')->nullable()->after('article_id')->constrained('quote_lines')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('purchase_lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('quote_line_id');
        });
    }
};
