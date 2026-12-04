<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\PurchaseStatus;
use App\Enums\QuoteLineCategory;
use App\Http\Controllers\Controller;
use App\Http\Resources\PurchaseResource;
use App\Models\Article;
use App\Models\Purchase;
use App\Models\PurchaseLine;
use App\Models\Quote;
use App\Models\QuoteLine;
use App\Support\DocumentNumber;
use App\Support\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Commander les articles d'un devis : les lignes choisies vont dans un achat en brouillon
 * (nouveau, chez un fournisseur, ou existant). Chaque ligne d'achat garde sa ligne de devis,
 * pour savoir ce qui est déjà commandé ; les achats annulés ne comptent pas.
 */
class QuotePurchaseController extends Controller
{
    /**
     * GET /api/v1/quotes/{id}/purchases — `ordered` : quantité déjà commandée par ligne du devis
     * ({quote_line_id: quantité}) ; `purchases` : achats qui reprennent des lignes du devis.
     */
    public function index(Request $request, Quote $quote): JsonResponse
    {
        $this->authorize('view', $quote);
        $this->authorize('viewAny', Purchase::class);

        $lines = $this->purchaseLines($quote);
        $purchases = Purchase::query()->visibleTo($request->user())
            ->whereIn('id', $lines->pluck('purchase_id')->unique())
            ->with('provider:id,name')->latest('id')->get();

        return response()->json(['data' => [
            'ordered' => (object) $lines->groupBy('quote_line_id')->map(fn ($g) => round((float) $g->sum('quantity'), 2))->all(),
            // Fournisseur de chaque ligne à commander (hors forfaits), ou ce qui manque
            'providers' => (object) $this->orderableLines($quote)->mapWithKeys(fn (QuoteLine $l) => [$l->id => $this->providerOf($l)])->all(),
            'purchases' => $purchases->map(fn (Purchase $p) => [
                'id' => $p->id,
                'number' => $p->number,
                'title' => $p->title,
                'status' => ['value' => $p->status->value, 'label' => $p->status->label()],
                'provider' => $p->provider ? ['id' => $p->provider->id, 'name' => $p->provider->name] : null,
                'can_edit' => $p->isDraft() && $request->user()->can('update', $p),
            ])->values(),
        ]]);
    }

    /**
     * POST /api/v1/quotes/{id}/purchases — `lines` : [{quote_line_id, quantity}] ;
     * `purchase_id` (achat en brouillon) ou `provider_id` (+ `title`) pour un nouvel achat, rattaché au projet du devis.
     * Article, désignation, référence et unité viennent de la ligne du devis ; le prix d'achat (avec costs.view)
     * est le coût de l'article du stock lié, sinon le coût de la ligne. Une ligne déjà dans l'achat voit sa quantité augmenter.
     */
    public function store(Request $request, Quote $quote): JsonResponse
    {
        $this->authorize('view', $quote);
        if (! $request->filled('purchase_id') && ! $request->filled('provider_id')) {
            return $this->split($request, $quote);
        }
        $data = $request->validate([
            'purchase_id' => ['required_without:provider_id', 'nullable', 'integer', Rule::exists('purchases', 'id')->whereNull('deleted_at')],
            'provider_id' => ['required_without:purchase_id', 'nullable', 'integer', Rule::exists('providers', 'id')->whereNull('deleted_at')],
            'title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'lines' => ['required', 'array', 'min:1', 'max:500'],
            'lines.*.quote_line_id' => ['required', 'integer', 'distinct', Rule::exists('quote_lines', 'id')->whereIn('quote_section_id', $quote->sections()->pluck('id')->all())],
            'lines.*.quantity' => ['required', 'numeric', 'min:0.01', 'max:9999999'],
        ], [], [
            'purchase_id' => 'achat', 'provider_id' => 'fournisseur', 'title' => 'objet',
            'lines' => 'lignes', 'lines.*.quote_line_id' => 'ligne du devis', 'lines.*.quantity' => 'quantité',
        ]);

        $services = QuoteLine::query()->whereIn('id', array_column($data['lines'], 'quote_line_id'))
            ->where('category', QuoteLineCategory::Service->value)->pluck('designation');
        abort_if($services->isNotEmpty(), 422, 'Les forfaits ne se commandent pas : '.$services->implode(' ; ').'.');

        $user = $request->user();
        $created = empty($data['purchase_id']);
        $purchase = null;
        if ($created) {
            $this->authorize('create', Purchase::class);
        } else {
            $purchase = Purchase::findOrFail($data['purchase_id']);
            $this->authorize('update', $purchase);
            abort_unless($purchase->isDraft(), 422, "L'achat {$purchase->number} est « {$purchase->status->label()} » : choisissez un achat en brouillon ou créez-en un.");
        }

        $purchase = DB::transaction(function () use ($data, $quote, $user, $created, $purchase) {
            if ($created) {
                $purchase = new Purchase([
                    'provider_id' => $data['provider_id'],
                    'project_id' => $quote->project_id,
                    'title' => ($data['title'] ?? null) ?: "Devis {$quote->number} — {$quote->title}",
                ]);
                $purchase->number = DocumentNumber::next('purchase_order');
                $purchase->vat_rate = (float) Settings::get('vat_rate');
                $purchase->created_by = $user->id;
                $purchase->save();
            }

            $this->addLines($purchase, $data['lines'], $user->can('costs.view'));

            return $purchase;
        });

        return (new PurchaseResource($purchase->refresh()->load(PurchaseController::FULL)))
            ->response()->setStatusCode($created ? 201 : 200);
    }

    /**
     * POST /api/v1/quotes/{id}/purchases sans achat ni fournisseur — `lines` : [{quote_line_id, quantity}].
     * Les lignes sont réparties par fournisseur de l'article du stock lié : un achat en brouillon par fournisseur
     * (celui qui reprend déjà des lignes de ce devis s'il existe, sinon un nouveau, rattaché au projet du devis).
     * Les forfaits et les lignes sans fournisseur (non liées au stock, article sans fournisseur) sont refusés.
     * Réponse : les achats concernés ; `meta.created` : nombre d'achats créés.
     */
    private function split(Request $request, Quote $quote): JsonResponse
    {
        $orderable = $this->orderableLines($quote)->keyBy('id');
        $data = $request->validate([
            'lines' => ['required', 'array', 'min:1', 'max:500'],
            'lines.*.quote_line_id' => ['required', 'integer', 'distinct', Rule::exists('quote_lines', 'id')->whereIn('quote_section_id', $quote->sections()->pluck('id')->all())],
            'lines.*.quantity' => ['required', 'numeric', 'min:0.01', 'max:9999999'],
        ], [], ['lines' => 'lignes', 'lines.*.quote_line_id' => 'ligne du devis', 'lines.*.quantity' => 'quantité']);

        $user = $request->user();
        $groups = [];
        $refused = [];
        foreach ($data['lines'] as $wanted) {
            $line = $orderable[$wanted['quote_line_id']] ?? null;
            $provider = $line ? $this->providerOf($line)['provider'] : null;
            if (! $provider) {
                $refused[] = $line?->designation ?? QuoteLine::find($wanted['quote_line_id'])?->designation;

                continue;
            }
            $groups[$provider['id']][] = $wanted;
        }
        abort_if($refused !== [], 422, 'Sans fournisseur ou forfait, à retirer : '.implode(' ; ', $refused).'.');

        $quoteLineIds = QuoteLine::query()->whereIn('quote_section_id', $quote->sections()->pluck('id'))->pluck('id');
        $created = 0;
        $purchases = DB::transaction(function () use ($groups, $quote, $user, $quoteLineIds, &$created) {
            $purchases = [];
            foreach ($groups as $providerId => $lines) {
                // Brouillon de ce fournisseur qui reprend déjà ce devis : on le complète
                $purchase = Purchase::query()->where('provider_id', $providerId)->where('status', PurchaseStatus::Draft->value)
                    ->whereHas('lines', fn ($q) => $q->whereIn('quote_line_id', $quoteLineIds))
                    ->latest('id')->get()->first(fn (Purchase $p) => $user->can('update', $p));
                if (! $purchase) {
                    abort_unless($user->can('create', Purchase::class), 403, "Vous ne pouvez pas créer d'achat.");
                    $purchase = new Purchase(['provider_id' => $providerId, 'project_id' => $quote->project_id, 'title' => "Devis {$quote->number} — {$quote->title}"]);
                    $purchase->number = DocumentNumber::next('purchase_order');
                    $purchase->vat_rate = (float) Settings::get('vat_rate');
                    $purchase->created_by = $user->id;
                    $purchase->save();
                    $created++;
                }
                $this->addLines($purchase, $lines, $user->can('costs.view'));
                $purchases[] = $purchase;
            }

            return $purchases;
        });

        return PurchaseResource::collection(collect($purchases)->map(fn (Purchase $p) => $p->refresh()->load(PurchaseController::FULL)))
            ->additional(['meta' => ['created' => $created]])
            ->response()->setStatusCode($created ? 201 : 200);
    }

    /**
     * Ajoute les lignes du devis à l'achat ; une ligne déjà dans l'achat voit sa quantité augmenter.
     * Prix d'achat (avec costs.view) : coût de l'article du stock lié, sinon coût de la ligne.
     *
     * @param  list<array{quote_line_id: int, quantity: float|int|string}>  $lines
     */
    private function addLines(Purchase $purchase, array $lines, bool $costs): void
    {
        $quoteLines = QuoteLine::query()->whereIn('id', array_column($lines, 'quote_line_id'))->get()->keyBy('id');
        $articles = Article::withTrashed()->whereIn('id', $quoteLines->pluck('article_id')->filter())->get()->keyBy('id');
        $existing = $purchase->lines()->whereNotNull('quote_line_id')->get()->keyBy('quote_line_id');
        $position = (int) $purchase->lines()->max('position');

        foreach ($lines as $wanted) {
            $source = $quoteLines[$wanted['quote_line_id']];
            $quantity = round((float) $wanted['quantity'], 2);
            if ($line = $existing[$source->id] ?? null) {
                $line->update(['quantity' => round($line->quantity + $quantity, 2)]);

                continue;
            }
            $article = $source->article_id ? ($articles[$source->article_id] ?? null) : null;
            $purchase->lines()->create([
                'position' => ++$position,
                'quote_line_id' => $source->id,
                // Article retiré du stock : la ligne reste, sans lien
                'article_id' => $article && ! $article->trashed() ? $article->id : null,
                'designation' => $source->designation,
                'reference' => $source->reference,
                'unit' => $source->unit,
                'quantity' => $quantity,
                ...($costs ? ['unit_cost' => $article && $article->unit_cost > 0 ? $article->unit_cost : $source->unit_cost] : []),
            ]);
        }
        $purchase->recalculate();
    }

    /** Lignes à commander du devis : tout sauf les forfaits, avec l'article et son fournisseur. */
    private function orderableLines(Quote $quote)
    {
        return QuoteLine::query()->whereIn('quote_section_id', $quote->sections()->pluck('id'))
            ->where('category', '!=', QuoteLineCategory::Service->value)
            ->with('article:id,provider_id,deleted_at', 'article.provider:id,name,deleted_at')
            ->get();
    }

    /**
     * Fournisseur d'une ligne : celui de l'article du stock lié.
     *
     * @return array{provider: array{id: int, name: string}|null, missing: 'no_article'|'no_provider'|null}
     */
    private function providerOf(QuoteLine $line): array
    {
        $article = $line->article;
        if (! $article || $article->trashed()) {
            return ['provider' => null, 'missing' => 'no_article'];
        }
        $provider = $article->provider;
        if (! $provider || $provider->trashed()) {
            return ['provider' => null, 'missing' => 'no_provider'];
        }

        return ['provider' => ['id' => $provider->id, 'name' => $provider->name], 'missing' => null];
    }

    /** Lignes d'achat (hors achats annulés ou supprimés) qui reprennent des lignes de ce devis. */
    private function purchaseLines(Quote $quote)
    {
        $lineIds = QuoteLine::query()->whereIn('quote_section_id', $quote->sections()->pluck('id'))->pluck('id');

        return PurchaseLine::query()
            ->whereIn('quote_line_id', $lineIds)
            ->whereHas('purchase', fn ($q) => $q->where('status', '!=', PurchaseStatus::Cancelled->value))
            ->get(['id', 'purchase_id', 'quote_line_id', 'quantity']);
    }
}
