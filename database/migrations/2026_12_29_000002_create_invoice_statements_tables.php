<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Relevés de factures : plusieurs factures déjà émises d'un client réunies dans un document (REL-2026-0001).
 * Chaque facture garde son numéro, ses paiements et son écriture ; le relevé n'ajoute rien en comptabilité.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoice_statements', function (Blueprint $table) {
            $table->id();
            $table->uuid('client_uuid')->nullable()->unique();
            $table->string('number', 50)->unique();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->string('title');
            $table->text('notes')->nullable();
            $table->date('issued_at');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('invoice_statement_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_statement_id')->constrained()->cascadeOnDelete();
            $table->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            $table->unique(['invoice_statement_id', 'invoice_id'], 'statement_invoice_unique');
        });
        Schema::table('quote_emails', function (Blueprint $table) {
            $table->foreignId('invoice_statement_id')->nullable()->constrained()->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('quote_emails', fn (Blueprint $table) => $table->dropConstrainedForeignId('invoice_statement_id'));
        Schema::dropIfExists('invoice_statement_items');
        Schema::dropIfExists('invoice_statements');
    }
};
