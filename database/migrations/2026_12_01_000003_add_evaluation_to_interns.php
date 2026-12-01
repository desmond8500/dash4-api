<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Stagiaires : établissement, thème, tuteur et professeur suiveur, fiche d'évaluation (modèle ESP). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('interns', function (Blueprint $table) {
            $table->string('school')->nullable()->after('end_date');
            $table->string('department')->nullable()->after('school');
            $table->string('topic', 500)->nullable()->after('department');
            $table->string('company_tutor')->nullable()->after('topic');
            $table->string('academic_supervisor')->nullable()->after('company_tutor');
            $table->json('evaluation')->nullable()->after('notes');
        });
    }

    public function down(): void
    {
        Schema::table('interns', function (Blueprint $table) {
            $table->dropColumn(['school', 'department', 'topic', 'company_tutor', 'academic_supervisor', 'evaluation']);
        });
    }
};
