<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\ArticleProvider — prix et dernier prix payé avec costs.view seulement. */
class ArticleProviderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = $request->user();

        return [
            'id' => $this->id,
            'article_id' => $this->article_id,
            'provider_id' => $this->provider_id,
            'provider' => $this->whenLoaded('provider', fn () => $this->provider ? [
                'id' => $this->provider->id, 'name' => $this->provider->name, 'phone' => $this->provider->phone, 'email' => $this->provider->email,
                'deleted' => $this->provider->trashed(),
            ] : null),
            'article' => $this->whenLoaded('article', fn () => $this->article ? [
                'id' => $this->article->id, 'designation' => $this->article->designation, 'reference' => $this->article->reference,
                'quantity' => $this->article->quantity, 'min_quantity' => $this->article->min_quantity, 'is_low' => $this->article->isLow(),
            ] : null),
            'is_preferred' => $this->relationLoaded('article') ? $this->isPreferred() : null,
            'provider_reference' => $this->provider_reference,
            'lead_time_days' => $this->lead_time_days,
            'min_order_quantity' => $this->min_order_quantity,
            'url' => $this->url,
            'notes' => $this->notes,
            'is_active' => $this->is_active,
            $this->mergeWhen((bool) $user?->can('costs.view'), fn () => [
                'unit_cost' => $this->unit_cost,
                'foreign_price' => $this->foreign_price,
                'foreign_currency' => $this->foreign_currency,
                'price_updated_at' => $this->price_updated_at?->toDateString(),
                'last_purchase_cost' => $this->last_purchase_cost,
                'last_purchased_at' => $this->last_purchased_at?->toDateString(),
            ]),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
