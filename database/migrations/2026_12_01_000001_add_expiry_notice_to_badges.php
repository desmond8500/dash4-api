<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Date de l'alerte « expire dans 30 jours » d'un badge : une seule alerte par date de validité. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('badges', function (Blueprint $table) {
            $table->timestamp('expiry_notified_at')->nullable()->after('returned_at');
        });
    }

    public function down(): void
    {
        Schema::table('badges', function (Blueprint $table) {
            $table->dropColumn('expiry_notified_at');
        });
    }
};
