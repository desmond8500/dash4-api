<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sous-projets (22/12/2026) : un seul niveau (un sous-projet n'en a pas d'autres). `client_branding` :
 * les documents du sous-projet portent le client du projet parent à la place de l'entreprise.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->foreignId('parent_id')->nullable()->after('client_id')->constrained('projects')->nullOnDelete();
            $table->boolean('client_branding')->default(false)->after('parent_id');
        });
    }

    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->dropConstrainedForeignId('parent_id');
            $table->dropColumn('client_branding');
        });
    }
};
