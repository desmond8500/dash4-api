<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Articles vendus par plusieurs fournisseurs (27/12/2026) : une offre par couple article–fournisseur
 * (référence chez le fournisseur, prix, délai, minimum de commande, lien, dernier prix payé).
 * `articles.provider_id` reste le fournisseur principal ; le coût de l'article suit le prix de son offre.
 *
 * Reprise : une offre par article qui a un fournisseur (prix = coût actuel), puis le dernier prix payé
 * à chaque fournisseur d'après les achats réceptionnés.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('article_providers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('article_id')->constrained()->cascadeOnDelete();
            $table->foreignId('provider_id')->constrained()->cascadeOnDelete();
            $table->string('provider_reference', 100)->nullable();
            $table->decimal('unit_cost', 15, 2)->nullable();
            $table->decimal('foreign_price', 14, 2)->nullable();
            $table->string('foreign_currency', 3)->nullable();
            $table->date('price_updated_at')->nullable();
            $table->decimal('last_purchase_cost', 15, 2)->nullable();
            $table->date('last_purchased_at')->nullable();
            $table->unsignedSmallInteger('lead_time_days')->nullable();
            $table->decimal('min_order_quantity', 12, 2)->nullable();
            $table->string('url', 2000)->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['article_id', 'provider_id']);
        });

        $now = now();
        DB::table('articles')->whereNotNull('provider_id')->orderBy('id')->chunk(500, function ($articles) use ($now) {
            DB::table('article_providers')->insertOrIgnore($articles->map(fn ($a) => [
                'article_id' => $a->id,
                'provider_id' => $a->provider_id,
                'unit_cost' => $a->unit_cost,
                'foreign_price' => $a->foreign_price,
                'foreign_currency' => $a->foreign_currency,
                'price_updated_at' => $a->updated_at ? substr((string) $a->updated_at, 0, 10) : null,
                'created_at' => $now,
                'updated_at' => $now,
            ])->all());
        });

        // Dernier prix payé à chaque fournisseur (lignes réceptionnées, de la plus ancienne à la plus récente)
        DB::table('purchase_lines')
            ->join('purchases', 'purchases.id', '=', 'purchase_lines.purchase_id')
            ->join('articles', 'articles.id', '=', 'purchase_lines.article_id')
            ->join('providers', 'providers.id', '=', 'purchases.provider_id')
            ->whereNotNull('purchase_lines.article_id')
            ->where('purchase_lines.received_quantity', '>', 0)
            ->where('purchase_lines.unit_cost', '>', 0)
            ->orderBy('purchases.received_at')->orderBy('purchase_lines.id')
            ->select('purchase_lines.article_id', 'purchases.provider_id', 'purchase_lines.unit_cost', 'purchases.received_at', 'purchases.updated_at')
            ->get()
            ->each(function ($line) use ($now) {
                $date = substr((string) ($line->received_at ?? $line->updated_at), 0, 10) ?: null;
                $key = ['article_id' => $line->article_id, 'provider_id' => $line->provider_id];
                if (DB::table('article_providers')->where($key)->exists()) {
                    DB::table('article_providers')->where($key)->update(['last_purchase_cost' => $line->unit_cost, 'last_purchased_at' => $date]);
                } else {
                    DB::table('article_providers')->insert([...$key, 'unit_cost' => $line->unit_cost, 'price_updated_at' => $date,
                        'last_purchase_cost' => $line->unit_cost, 'last_purchased_at' => $date, 'created_at' => $now, 'updated_at' => $now]);
                }
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('article_providers');
    }
};
