<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stagiaires : fiche (prénom, nom, année du stage, dates de début et de fin), compte Dash4 facultatif pour
 * reprendre ses tâches et journaux, et activités notées à la main par le tuteur.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('interns', function (Blueprint $table) {
            $table->id();
            $table->string('firstname');
            $table->string('lastname');
            $table->unsignedSmallInteger('year');
            $table->date('start_date');
            $table->date('end_date');
            // Compte Dash4 du stagiaire, s'il en a un : ses tâches et journaux entrent dans le rapport
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['year', 'start_date']);
            $table->index('updated_at');
        });

        Schema::create('intern_activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('intern_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->string('title');
            $table->text('description')->nullable();
            $table->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['intern_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('intern_activities');
        Schema::dropIfExists('interns');
    }
};
