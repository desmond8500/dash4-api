<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Visites de chantier : carte des besoins du client (arbre de nœuds en JSON), informations du client ou du
 * prospect, devis généré. Identifiée par `uuid` (créée hors ligne sur le téléphone ou la tablette).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_surveys', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('title');
            $table->foreignId('client_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
            $table->json('prospect')->nullable();
            $table->string('address', 500)->nullable();
            $table->date('visited_at')->nullable();
            $table->text('notes')->nullable();
            $table->json('nodes')->nullable();
            $table->unsignedInteger('revision')->default(0);
            $table->foreignId('quote_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->index('updated_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_surveys');
    }
};
