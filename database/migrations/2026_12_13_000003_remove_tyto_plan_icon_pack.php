<?php

use App\Models\PlanIcon;
use Illuminate\Database\Migrations\Migration;

/**
 * Retrait du pack d'icônes TYTO (images vectorisées des maquettes, provisoires) de la bibliothèque des plans.
 * Les icônes passent à la corbeille (restaurables) ; les repères qui les utilisaient prennent l'icône de leur article
 * ou le symbole par défaut.
 */
return new class extends Migration
{
    public function up(): void
    {
        PlanIcon::query()->where('slug', 'like', 'tyto-%')->get()->each->delete();
    }

    public function down(): void
    {
        PlanIcon::onlyTrashed()->where('slug', 'like', 'tyto-%')->get()->each->restore();
    }
};
