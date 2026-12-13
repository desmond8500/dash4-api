<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Icônes image des plans à couleur modifiable : l'image est recolorée (teinte choisie, nuances gardées). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plan_icons', function (Blueprint $table) {
            $table->boolean('tintable')->default(false)->after('mime');
        });
        // Le pack TYTO (pictogrammes d'une seule teinte) est recolorable
        DB::table('plan_icons')->where('slug', 'like', 'tyto-%')->update(['tintable' => true]);
    }

    public function down(): void
    {
        Schema::table('plan_icons', fn (Blueprint $table) => $table->dropColumn('tintable'));
    }
};
