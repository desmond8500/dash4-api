<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Emplacements imbriqués (magasin › armoire › étagère › bac) : chaque emplacement peut être rangé dans un autre.
 * Le nom n'est plus unique partout, seulement entre emplacements d'un même parent (vérifié par l'API) :
 * deux armoires peuvent avoir chacune leur « Étagère 1 ».
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('storage_locations', function (Blueprint $table) {
            $table->foreignId('parent_id')->nullable()->after('id')->constrained('storage_locations')->restrictOnDelete();
            $table->dropUnique(['name']);
            $table->index(['parent_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::table('storage_locations', function (Blueprint $table) {
            $table->dropIndex(['parent_id', 'name']);
            $table->dropConstrainedForeignId('parent_id');
            $table->unique('name');
        });
    }
};
