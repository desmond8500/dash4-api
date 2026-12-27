<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\ArticleProviderResource;
use App\Models\Article;
use App\Models\ArticleProvider;
use App\Models\Provider;
use App\Support\ArticleOffers;
use App\Support\ImportCost;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Fournisseurs d'un article (offres) : stock.view pour les voir (prix avec costs.view), stock.update pour les gérer,
 * costs.view pour saisir les prix. Le coût de l'article suit le prix de l'offre du fournisseur principal.
 */
class ArticleProviderController extends Controller
{
    /** GET /api/v1/articles/{id}/providers — principal en tête, puis actifs du moins cher au plus cher. */
    public function index(Request $request, Article $article): AnonymousResourceCollection
    {
        $this->authorize('view', $article);
        $offers = $article->offers()->with('provider')->get()->each->setRelation('article', $article);

        return ArticleProviderResource::collection($this->sorted($offers, $article));
    }

    /** GET /api/v1/providers/{id}/articles — articles que vend ce fournisseur (principal ou non). */
    public function forProvider(Request $request, Provider $provider): AnonymousResourceCollection
    {
        $this->authorize('view', $provider);
        abort_unless($request->user()->can('stock.view'), 403);
        $offers = $provider->offers()->with('article')->whereHas('article')->get()
            ->sortBy(fn (ArticleProvider $o) => mb_strtolower($o->article->designation))->values();

        return ArticleProviderResource::collection($offers);
    }

    /** POST /api/v1/articles/{id}/providers — `preferred` : en faire le fournisseur principal (d'office s'il n'y en a pas). */
    public function store(Request $request, Article $article): JsonResponse
    {
        $this->authorize('update', $article);
        $data = $this->validated($request, null, $article);
        $this->ensureCanSetPrices($request, $data);
        abort_if($article->offers()->where('provider_id', $data['provider_id'])->exists(), 422, 'Ce fournisseur est déjà dans la liste de cet article.');

        $offer = DB::transaction(function () use ($article, $data) {
            $offer = $article->offers()->create([
                ...array_diff_key($data, ['preferred' => true]),
                ...(array_key_exists('unit_cost', $data) ? ['price_updated_at' => now()->toDateString()] : []),
            ]);
            if (! empty($data['preferred']) || ! $article->provider_id) {
                ArticleOffers::makePreferred($offer);
            }

            return $offer;
        });

        return $this->one($offer)->response()->setStatusCode(201);
    }

    /** PATCH /api/v1/article-providers/{id} */
    public function update(Request $request, ArticleProvider $offer): ArticleProviderResource
    {
        $article = Article::withTrashed()->findOrFail($offer->article_id);
        $this->authorize('update', $article);
        $data = $this->validated($request, $offer, $article);
        $this->ensureCanSetPrices($request, $data);
        abort_if(($data['is_active'] ?? true) === false && $offer->provider_id === $article->provider_id, 422,
            'Le fournisseur principal reste actif : choisissez-en un autre avant de le désactiver.');

        DB::transaction(function () use ($offer, $data) {
            $priceChanged = array_intersect(array_keys($data), ['unit_cost', 'foreign_price', 'foreign_currency']) !== [];
            $offer->fill(array_diff_key($data, ['preferred' => true]));
            if ($priceChanged && $offer->isDirty(['unit_cost', 'foreign_price', 'foreign_currency'])) {
                $offer->price_updated_at = now()->toDateString();
            }
            $offer->save();
            if (! empty($data['preferred'])) {
                ArticleOffers::makePreferred($offer);
            } elseif ($priceChanged) {
                ArticleOffers::applyToArticle($offer);
            }
        });

        return $this->one($offer);
    }

    /** POST /api/v1/article-providers/{id}/preferred — devient le fournisseur principal ; son prix devient le coût. */
    public function preferred(ArticleProvider $offer): ArticleProviderResource
    {
        $this->authorize('update', Article::withTrashed()->findOrFail($offer->article_id));
        DB::transaction(fn () => ArticleOffers::makePreferred($offer));

        return $this->one($offer);
    }

    /** DELETE /api/v1/article-providers/{id} — le principal ne s'enlève que s'il est seul (l'article n'a alors plus de fournisseur). */
    public function destroy(ArticleProvider $offer): JsonResponse
    {
        $article = Article::withTrashed()->findOrFail($offer->article_id);
        $this->authorize('update', $article);
        if ($offer->provider_id === $article->provider_id) {
            abort_if($article->offers()->whereKeyNot($offer->id)->exists(), 422, "C'est le fournisseur principal : choisissez-en un autre avant de l'enlever.");
            $article->forceFill(['provider_id' => null])->save();
        }
        $offer->delete();

        return response()->json(['message' => 'Fournisseur enlevé de cet article.']);
    }

    private function one(ArticleProvider $offer): ArticleProviderResource
    {
        return new ArticleProviderResource($offer->refresh()->load(['provider', 'article']));
    }

    /** Principal d'abord, puis offres actives par prix croissant (sans prix à la fin), puis inactives. */
    private function sorted($offers, Article $article)
    {
        return $offers->sortBy([
            fn ($a, $b) => ($b->provider_id === $article->provider_id) <=> ($a->provider_id === $article->provider_id),
            fn ($a, $b) => $b->is_active <=> $a->is_active,
            fn ($a, $b) => ($a->unit_cost ?? PHP_FLOAT_MAX) <=> ($b->unit_cost ?? PHP_FLOAT_MAX),
            fn ($a, $b) => strcasecmp((string) $a->provider?->name, (string) $b->provider?->name),
        ])->values();
    }

    private function ensureCanSetPrices(Request $request, array $data): void
    {
        if (array_intersect(array_keys($data), ['unit_cost', 'foreign_price', 'foreign_currency']) !== []) {
            abort_unless($request->user()->can('costs.view'), 403, "Vous ne pouvez pas saisir les prix d'achat.");
        }
    }

    /** Prix en devise renseigné : le prix en F CFA en est calculé, comme pour l'article. */
    private function validated(Request $request, ?ArticleProvider $offer, Article $article): array
    {
        $creating = $offer === null;
        $data = $request->validate([
            'provider_id' => $creating
                ? ['required', 'integer', Rule::exists('providers', 'id')->whereNull('deleted_at')]
                : ['prohibited'],
            'provider_reference' => ['sometimes', 'nullable', 'string', 'max:100'],
            'unit_cost' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999999999'],
            'foreign_price' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999999'],
            'foreign_currency' => ['sometimes', 'nullable', 'required_with:foreign_price', 'in:EUR,USD'],
            'lead_time_days' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:3650'],
            'min_order_quantity' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:9999999'],
            'url' => ['sometimes', 'nullable', 'url', 'max:2000'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'is_active' => ['sometimes', 'boolean'],
            'preferred' => ['sometimes', 'boolean'],
        ], ['provider_id.prohibited' => "Le fournisseur d'une offre ne change pas : ajoutez-en une autre."], [
            'provider_id' => 'fournisseur', 'provider_reference' => 'référence fournisseur', 'unit_cost' => "prix d'achat",
            'foreign_price' => 'prix en devise', 'foreign_currency' => 'devise', 'lead_time_days' => 'délai',
            'min_order_quantity' => 'minimum de commande', 'url' => 'lien',
        ]);

        if (array_key_exists('foreign_price', $data) || array_key_exists('foreign_currency', $data)) {
            $price = array_key_exists('foreign_price', $data) ? $data['foreign_price'] : $offer?->foreign_price;
            if ($price === null || $price === '') {
                $data = [...$data, 'foreign_price' => null, 'foreign_currency' => null];
            } else {
                $currency = $data['foreign_currency'] ?? $offer?->foreign_currency ?? 'EUR';
                $data = [...$data, 'foreign_price' => (float) $price, 'foreign_currency' => $currency, 'unit_cost' => ImportCost::cfa((float) $price, $currency)];
            }
        }

        return $data;
    }
}
