<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Factures groupées : une facture de plusieurs devis acceptés d'un client, une ligne par devis.
 * `source_quote_id` : le devis que facture la ligne (compte dans son « déjà facturé »).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoice_lines', function (Blueprint $table) {
            $table->foreignId('source_quote_id')->nullable()->constrained('quotes')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('invoice_lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('source_quote_id');
        });
    }
};
