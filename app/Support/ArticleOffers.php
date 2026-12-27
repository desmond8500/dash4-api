<?php

namespace App\Support;

use App\Models\Article;
use App\Models\ArticleProvider;
use Carbon\CarbonInterface;

/**
 * Règles des offres fournisseurs d'un article :
 *  - le coût de l'article est le prix de l'offre de son fournisseur principal (`articles.provider_id`) ;
 *  - une réception d'achat enregistre le dernier prix payé au fournisseur de l'achat et, si les coûts sont mis à jour,
 *    devient le prix de son offre ; le coût de l'article ne change que pour le fournisseur principal
 *    (un article sans fournisseur prend celui de l'achat comme principal).
 */
final class ArticleOffers
{
    /** Offre du fournisseur principal recopiée depuis l'article (coût, prix en devise), créée au besoin. */
    public static function syncFromArticle(Article $article): void
    {
        if (! $article->provider_id) {
            return;
        }
        $offer = ArticleProvider::query()->firstOrNew(['article_id' => $article->id, 'provider_id' => $article->provider_id]);
        $changed = ! $offer->exists
            || abs((float) $offer->unit_cost - (float) $article->unit_cost) > 0.001
            || $offer->foreign_price != $article->foreign_price
            || $offer->foreign_currency !== $article->foreign_currency;
        if (! $changed) {
            return;
        }
        $offer->fill([
            'unit_cost' => $article->unit_cost,
            'foreign_price' => $article->foreign_price,
            'foreign_currency' => $article->foreign_currency,
            'price_updated_at' => now()->toDateString(),
        ])->save();
    }

    /** L'offre du fournisseur principal donne son prix à l'article (s'il est connu). */
    public static function applyToArticle(ArticleProvider $offer): void
    {
        $article = Article::withTrashed()->find($offer->article_id);
        if (! $article || $article->provider_id !== $offer->provider_id || $offer->unit_cost === null) {
            return;
        }
        $article->forceFill([
            'unit_cost' => $offer->unit_cost,
            'foreign_price' => $offer->foreign_price,
            'foreign_currency' => $offer->foreign_currency,
        ])->save();
    }

    /** Ce fournisseur devient le principal ; son prix devient le coût de l'article s'il est connu. */
    public static function makePreferred(ArticleProvider $offer): void
    {
        $article = Article::withTrashed()->findOrFail($offer->article_id);
        $article->forceFill(['provider_id' => $offer->provider_id])->save();
        if (! $offer->is_active) {
            $offer->forceFill(['is_active' => true])->save();
        }
        self::applyToArticle($offer);
    }

    /** Réception d'une ligne d'achat : dernier prix payé, prix de l'offre et coût de l'article selon les règles. */
    public static function recordPurchase(Article $article, int $providerId, float $unitCost, CarbonInterface $at, bool $updateCosts): void
    {
        if ($unitCost <= 0) {
            return;
        }
        $offer = ArticleProvider::query()->firstOrNew(['article_id' => $article->id, 'provider_id' => $providerId]);
        $offer->fill(['last_purchase_cost' => $unitCost, 'last_purchased_at' => $at->toDateString()]);
        if (! $article->provider_id) {
            $article->forceFill(['provider_id' => $providerId])->save();
        }
        $preferred = $article->provider_id === $providerId;
        if ($updateCosts) {
            $offer->fill(['unit_cost' => $unitCost, 'foreign_price' => null, 'foreign_currency' => null, 'price_updated_at' => $at->toDateString()]);
        } elseif ($preferred) {
            // Coûts gardés : l'offre du principal reste au coût de l'article
            $offer->fill(['unit_cost' => $article->unit_cost, 'foreign_price' => $article->foreign_price, 'foreign_currency' => $article->foreign_currency]);
        } elseif ($offer->unit_cost === null) {
            $offer->fill(['unit_cost' => $unitCost, 'price_updated_at' => $at->toDateString()]);
        }
        $offer->save();

        if ($updateCosts && $preferred) {
            $article->forceFill(['unit_cost' => $unitCost, 'foreign_price' => null, 'foreign_currency' => null])->save();
        }
    }

    /** Prix d'achat et référence proposés pour une ligne d'achat chez ce fournisseur (offre active, sinon l'article). */
    public static function forPurchase(Article $article, ?int $providerId): array
    {
        $offer = $providerId
            ? ArticleProvider::query()->where(['article_id' => $article->id, 'provider_id' => $providerId])->first()
            : null;

        return [
            'reference' => $offer?->provider_reference ?: $article->reference,
            'unit_cost' => $offer && $offer->unit_cost !== null && $offer->unit_cost > 0 ? $offer->unit_cost : $article->unit_cost,
        ];
    }
}
