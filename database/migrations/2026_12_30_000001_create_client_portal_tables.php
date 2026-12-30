<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Espace client (30/12/2026) : comptes des clients (séparés de `users`), messages sur les devis,
 * et `client_visible` sur ce que l'équipe choisit de montrer.
 */
return new class extends Migration
{
    private const SHOWN = ['projects', 'journals', 'documents', 'reception_reports', 'invoices'];

    public function up(): void
    {
        Schema::create('client_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contact_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->string('email')->unique();
            // Vide tant que la personne n'a pas choisi son mot de passe
            $table->string('password')->nullable();
            $table->boolean('is_active')->default(true);
            // Lien d'invitation ou de mot de passe oublié : empreinte seulement
            $table->string('setup_token', 64)->nullable()->unique();
            $table->timestamp('setup_expires_at')->nullable();
            $table->timestamp('invited_at')->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('portal_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('quote_id')->constrained()->cascadeOnDelete();
            // Écrit par le client (client_account_id) ou par l'équipe (user_id) ; le nom reste si le compte disparaît
            $table->boolean('from_client');
            $table->foreignId('client_account_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('author_name');
            $table->text('body');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });

        foreach (self::SHOWN as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->boolean('client_visible')->default(false));
        }
    }

    public function down(): void
    {
        foreach (self::SHOWN as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('client_visible'));
        }
        Schema::dropIfExists('portal_messages');
        Schema::dropIfExists('client_accounts');
    }
};
