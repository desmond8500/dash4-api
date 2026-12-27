<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Offre d'un fournisseur pour un article : référence chez lui, prix, délai, minimum de commande, lien,
 * dernier prix payé. Le fournisseur principal reste `articles.provider_id` ; le coût de l'article suit son offre.
 */
#[Fillable([
    'article_id', 'provider_id', 'provider_reference', 'unit_cost', 'foreign_price', 'foreign_currency', 'price_updated_at',
    'last_purchase_cost', 'last_purchased_at', 'lead_time_days', 'min_order_quantity', 'url', 'notes', 'is_active',
])]
class ArticleProvider extends Model
{
    use HasFactory;

    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return [
            'unit_cost' => 'float',
            'foreign_price' => 'float',
            'last_purchase_cost' => 'float',
            'min_order_quantity' => 'float',
            'lead_time_days' => 'integer',
            'price_updated_at' => 'date',
            'last_purchased_at' => 'date',
            'is_active' => 'boolean',
        ];
    }

    public function article(): BelongsTo
    {
        return $this->belongsTo(Article::class)->withTrashed();
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(Provider::class)->withTrashed();
    }

    public function isPreferred(): bool
    {
        return $this->article?->provider_id === $this->provider_id;
    }
}
