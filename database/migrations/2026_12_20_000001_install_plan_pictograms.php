<?php

use App\Models\PlanIcon;
use App\Support\PlanIconLibrary;
use Illuminate\Database\Migrations\Migration;

/**
 * Pictogrammes en couleurs des plans (déclencheur manuel, extincteur, RIA, tuyau, caméras dômes) : ajoutés à la
 * bibliothèque quand elle est déjà installée ; sinon ils viendront avec le bouton « Bibliothèque standard ».
 */
return new class extends Migration
{
    public function up(): void
    {
        if (PlanIcon::withTrashed()->whereNotNull('slug')->where('slug', 'not like', 'illu-%')->exists()) {
            PlanIconLibrary::install(false, null, 'illu-');
        }
    }

    public function down(): void
    {
        PlanIcon::query()->where('slug', 'like', 'illu-%')->get()->each->delete();
    }
};
