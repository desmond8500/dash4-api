<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Baies (racks) d'un chantier et leurs éléments (panneau de brassage, switch, serveur, onduleur…),
 * placés par unité (U, comptées du bas), en face avant ou arrière, liés au besoin à un équipement du chantier.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('racks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('level_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('room_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->unsignedSmallInteger('height_u')->default(42);
            $table->unsignedSmallInteger('depth_mm')->nullable();
            $table->text('description')->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('rack_items', function (Blueprint $table) {
            $table->id();
            $table->uuid('client_uuid')->nullable()->unique();
            $table->foreignId('rack_id')->constrained()->cascadeOnDelete();
            $table->foreignId('equipment_id')->nullable()->constrained('equipment')->nullOnDelete();
            $table->string('type', 30);
            $table->string('label')->nullable();
            // Unité la plus basse occupée (1 = en bas de la baie) et hauteur en U
            $table->unsignedSmallInteger('position_u');
            $table->unsignedSmallInteger('height_u')->default(1);
            $table->string('face', 5)->default('front');
            $table->string('color', 7)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index(['rack_id', 'face', 'position_u']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rack_items');
        Schema::dropIfExists('racks');
    }
};
