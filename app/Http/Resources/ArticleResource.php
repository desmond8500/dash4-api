<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

/** @mixin \App\Models\Article — prix de vente avec prices.view, coût et coefficient avec costs.view. */
class ArticleResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = $request->user();

        return [
            'id' => $this->id,
            'client_uuid' => $this->client_uuid,
            'designation' => $this->designation,
            'reference' => $this->reference,
            'barcode' => $this->barcode,
            'description' => $this->description,
            'category' => ['value' => $this->category->value, 'label' => $this->category->label()],
            'unit' => $this->unit,
            'brand_id' => $this->brand_id,
            'brand' => $this->whenLoaded('brand', fn () => $this->brand ? ['id' => $this->brand->id, 'name' => $this->brand->name] : null),
            'provider_id' => $this->provider_id,
            'provider' => $this->whenLoaded('provider', fn () => $this->provider ? ['id' => $this->provider->id, 'name' => $this->provider->name] : null),
            // Fournisseurs (offres) : nombre, pour le compteur de l'onglet de la fiche
            'providers_count' => $this->whenLoaded('offers', fn () => $this->offers->count()),
            'quantity' => $this->quantity,
            // Stock d'occasion (déposé d'un chantier, retourné…), à part du neuf : ni seuil ni achat
            'used_quantity' => $this->used_quantity,
            'min_quantity' => $this->min_quantity,
            'is_low' => $this->isLow(),
            'storage_location_id' => $this->storage_location_id,
            'plan_icon_id' => $this->plan_icon_id,
            'storage_location' => $this->whenLoaded('storageLocation', fn () => $this->storageLocation ? ['id' => $this->storageLocation->id, 'name' => $this->storageLocation->name, 'code' => $this->storageLocation->code, 'path' => $this->storageLocation->path()] : null),
            // Chemin de l'emplacement (« Magasin › Armoire A › Étagère 2 »), pour l'affichage et la recherche
            'location' => $this->relationLoaded('storageLocation') ? $this->storageLocation?->path() : null,
            'weight' => $this->weight,
            'image_url' => $this->image_path ? Storage::disk('public')->url($this->image_path) : null,
            // Marge autour de la photo, en % de son cadre (0 à 30)
            'image_padding' => (int) $this->image_padding,
            'is_active' => $this->is_active,
            $this->mergeWhen((bool) $user?->can('prices.view'), fn () => ['unit_price' => $this->unitPrice()]),
            $this->mergeWhen((bool) $user?->can('costs.view'), fn () => [
                'unit_cost' => $this->unit_cost,
                'coefficient' => $this->coefficient,
                // Prix d'achat à l'étranger (le coût ci-dessus en est calculé)
                'foreign_price' => $this->foreign_price,
                'foreign_currency' => $this->foreign_currency,
                'stock_value' => (int) round(max(0, $this->quantity) * $this->unit_cost),
            ]),
            'dependencies' => $this->whenLoaded('dependencies', fn () => $this->dependencies->map(fn ($d) => [
                'id' => $d->id,
                'designation' => $d->designation,
                'reference' => $d->reference,
                'unit' => $d->unit,
                'quantity' => (float) $d->pivot->quantity,
                'stock' => $d->quantity,
            ])->values()),
            'movements' => $this->whenLoaded('movements', fn () => StockMovementResource::collection($this->movements)->resolve($request)),
            'can' => [
                'update' => (bool) $user?->can('update', $this->resource),
                'delete' => (bool) $user?->can('delete', $this->resource),
                'move' => (bool) $user?->can('move', $this->resource),
            ],
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'deleted_at' => $this->deleted_at?->toIso8601String(),
        ];
    }
}
