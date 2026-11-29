<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Devis groupés : un devis de type « grouped », lié à un client, regroupe plusieurs petits devis de ce
 * client pour les facturer en une fois. Chaque devis regroupé y a une ligne (source_quote_id) tenue à jour.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quotes', function (Blueprint $table) {
            $table->string('kind', 20)->default('standard')->after('status');
            $table->foreignId('group_quote_id')->nullable()->after('kind')->constrained('quotes')->nullOnDelete();
        });
        Schema::table('quote_lines', function (Blueprint $table) {
            $table->foreignId('source_quote_id')->nullable()->constrained('quotes')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('quote_lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('source_quote_id');
        });
        Schema::table('quotes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('group_quote_id');
            $table->dropColumn('kind');
        });
    }
};
