<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\PaymentMethod;
use App\Enums\PurchaseStatus;
use App\Enums\StockMovementType;
use App\Http\Controllers\Controller;
use App\Http\Resources\PurchaseResource;
use App\Models\Article;
use App\Models\Purchase;
use App\Models\PurchaseLine;
use App\Models\PurchasePayment;
use App\Models\PurchaseReception;
use App\Support\DocumentMailer;
use App\Support\MailProjects;
use App\Support\ArticleOffers;
use App\Support\DocumentNumber;
use App\Support\QuotePdf;
use App\Support\Settings;
use App\Support\Stock;
use App\Support\SyncQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Symfony\Component\HttpFoundation\Response;
use App\Support\PdfName;

/**
 * Achats : brouillon → (demande de prix) → commandé → reçu en partie → reçu (ou annulé).
 * Paiements au fournisseur : plusieurs règlements par achat commandé, comptés dans le bilan.
 * À la réception, les lignes liées à un article entrent en stock, et le coût de l'article
 * prend le dernier prix d'achat (au choix).
 */
class PurchaseController extends Controller
{
    public const FULL = ['provider', 'project:id,name', 'lines.article', 'lines.quoteLine.section.quote:id,number,title', 'receptions.receiver:id,firstname,lastname', 'payments.creator:id,firstname,lastname', 'emails.sender:id,firstname,lastname', 'creator:id,firstname,lastname'];

    /** GET /api/v1/purchases — filtres : status (liste), open=1 (à recevoir), payment_status (liste), unpaid=1 (commandés pas soldés), provider_id, project_id, search. */
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Purchase::class);
        $query = Purchase::query()->visibleTo($request->user())->with(['provider:id,name', 'project:id,name'])
            ->when($request->filled('status'), fn ($q) => $q->whereIn('status', explode(',', (string) $request->string('status'))))
            ->when($request->boolean('open'), fn ($q) => $q->whereIn('status', [PurchaseStatus::Ordered->value, PurchaseStatus::PartiallyReceived->value]))
            ->when($request->filled('payment_status'), fn ($q) => $q->whereIn('payment_status', explode(',', (string) $request->string('payment_status'))))
            ->when($request->boolean('unpaid'), fn ($q) => $q->whereIn('status', [PurchaseStatus::Ordered->value, PurchaseStatus::PartiallyReceived->value, PurchaseStatus::Received->value])
                ->where('payment_status', '!=', 'paid'))
            ->when($request->filled('provider_id'), fn ($q) => $q->where('provider_id', $request->integer('provider_id')))
            ->when($request->filled('project_id'), fn ($q) => $q->where('project_id', $request->integer('project_id')))
            ->when($request->filled('search'), function ($q) use ($request) {
                $term = '%'.$request->string('search').'%';
                $q->where(fn ($w) => $w->where('number', 'like', $term)->orWhere('price_request_number', 'like', $term)->orWhere('title', 'like', $term)
                    ->orWhereHas('provider', fn ($p) => $p->where('name', 'like', $term)));
            })
            ->latest('id');
        SyncQuery::apply($query, $request);

        return PurchaseResource::collection($query->paginate(SyncQuery::perPage($request)))->additional(SyncQuery::meta());
    }

    /**
     * POST /api/v1/purchases — `provider_id`, `project_id`, `title`, `expected_at`, `tax_mode` (vat | none),
     * `lines` facultatives ; `low_stock=1` : ajoute les articles de ce fournisseur sous leur seuil
     * (quantité pour revenir à deux fois le seuil).
     */
    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', Purchase::class);
        $data = $request->validate([
            'client_uuid' => ['nullable', 'uuid'],
            'provider_id' => ['required', 'integer', Rule::exists('providers', 'id')->whereNull('deleted_at')],
            ...$this->headerRules(),
            'low_stock' => ['sometimes', 'boolean'],
            'lines' => ['sometimes', 'array', 'max:500'],
            ...$this->lineRules('lines.*.', true),
        ], [], $this->attributes());

        if (! empty($data['client_uuid']) && $existing = Purchase::withTrashed()->where('client_uuid', $data['client_uuid'])->first()) {
            return $this->full($existing)->response()->setStatusCode(200);
        }
        $lines = $data['lines'] ?? [];
        $this->ensureCanSetCosts($request, $lines);

        $purchase = DB::transaction(function () use ($data, $lines, $request) {
            $purchase = new Purchase(array_diff_key($data, ['lines' => true, 'low_stock' => true]));
            $purchase->number = DocumentNumber::next('purchase_order');
            $purchase->vat_rate = (float) Settings::get('vat_rate');
            $purchase->created_by = $request->user()->id;
            $purchase->save();

            if (! empty($data['low_stock'])) {
                $lines = [...$lines, ...Article::query()->where('provider_id', $purchase->provider_id)->where('is_active', true)->low()
                    ->orderBy('designation')->get()
                    ->map(fn (Article $a) => ['article_id' => $a->id, 'quantity' => max(1, ceil($a->min_quantity * 2 - $a->quantity))])->all()];
            }
            foreach (array_values($lines) as $position => $line) {
                $purchase->lines()->create([...$this->fromArticle($line, $request, $purchase->provider_id), 'position' => $position]);
            }
            $purchase->recalculate();

            return $purchase;
        });

        return $this->full($purchase)->response()->setStatusCode(201);
    }

    public function show(Purchase $purchase): PurchaseResource
    {
        $this->authorize('view', $purchase);

        return $this->full($purchase);
    }

    /** PATCH /api/v1/purchases/{id} — brouillon ou demande de prix : tout ; ensuite : date prévue et notes. */
    public function update(Request $request, Purchase $purchase): PurchaseResource
    {
        $this->authorize('update', $purchase);
        $data = $request->validate([
            'provider_id' => ['sometimes', 'integer', Rule::exists('providers', 'id')->whereNull('deleted_at')],
            ...$this->headerRules(),
        ], [], $this->attributes());
        if (array_diff(array_keys($data), ['expected_at', 'notes']) !== []) {
            $this->ensureEditable($purchase);
        }
        $purchase->update($data);
        $purchase->recalculate();

        return $this->full($purchase);
    }

    public function addLine(Request $request, Purchase $purchase): PurchaseResource
    {
        $this->authorize('update', $purchase);
        $this->ensureEditable($purchase);
        $data = $request->validate($this->lineRules('', true), [], $this->attributes());
        $this->ensureCanSetCosts($request, [$data]);
        $purchase->lines()->create([...$this->fromArticle($data, $request, $purchase->provider_id), 'position' => (int) $purchase->lines()->max('position') + 1]);
        $purchase->recalculate();

        return $this->full($purchase);
    }

    public function updateLine(Request $request, PurchaseLine $line): PurchaseResource
    {
        $purchase = Purchase::findOrFail($line->purchase_id);
        $this->authorize('update', $purchase);
        $this->ensureEditable($purchase);
        $data = $request->validate($this->lineRules('', false), [], $this->attributes());
        $this->ensureCanSetCosts($request, [$data]);
        $line->update($data);
        $purchase->recalculate();

        return $this->full($purchase);
    }

    public function removeLine(PurchaseLine $line): PurchaseResource
    {
        $purchase = Purchase::findOrFail($line->purchase_id);
        $this->authorize('update', $purchase);
        $this->ensureEditable($purchase);
        $line->delete();
        $purchase->recalculate();

        return $this->full($purchase);
    }

    /**
     * POST /api/v1/purchases/{id}/price-request — le brouillon devient une demande de prix (numéro DP-…) :
     * PDF sans prix à envoyer au fournisseur, puis on saisit les prix reçus et on commande.
     */
    public function priceRequest(Purchase $purchase): PurchaseResource
    {
        $this->authorize('order', $purchase);
        abort_unless($purchase->isDraft(), 422, "Cet achat est « {$purchase->status->label()} » : seul un brouillon devient une demande de prix.");
        abort_if($purchase->lines()->doesntExist(), 422, 'Ajoutez au moins une ligne avant de demander les prix.');
        $purchase->forceFill([
            'status' => PurchaseStatus::PriceRequest,
            'price_request_number' => $purchase->price_request_number ?? DocumentNumber::next('price_request'),
            'price_requested_at' => now()->toDateString(),
        ])->save();

        return $this->full($purchase);
    }

    /** POST /api/v1/purchases/{id}/order — commande passée au fournisseur (`ordered_at`, aujourd'hui par défaut), depuis un brouillon ou une demande de prix. */
    public function order(Request $request, Purchase $purchase): PurchaseResource
    {
        $this->authorize('order', $purchase);
        abort_unless($purchase->isEditable(), 422, "Cet achat est « {$purchase->status->label()} » : il ne se commande plus.");
        $data = $request->validate(['ordered_at' => ['sometimes', 'date'], 'expected_at' => ['sometimes', 'nullable', 'date']], [], $this->attributes());
        abort_if($purchase->lines()->doesntExist(), 422, 'Ajoutez au moins une ligne avant de commander.');
        $purchase->forceFill([
            'status' => PurchaseStatus::Ordered,
            'ordered_at' => $data['ordered_at'] ?? now()->toDateString(),
            ...(array_key_exists('expected_at', $data) ? ['expected_at' => $data['expected_at']] : []),
        ])->save();

        return $this->full($purchase);
    }

    /**
     * POST /api/v1/purchases/{id}/merge — `ids` : brouillons du même fournisseur à fusionner dans celui-ci.
     * Leurs lignes rejoignent l'achat (même ligne de devis, ou même article au même prix sans devis : quantités
     * additionnées), avec leurs notes, liens, documents et commentaires ; leurs remarques sont ajoutées à la suite.
     * Les achats fusionnés partent à la corbeille.
     */
    public function merge(Request $request, Purchase $purchase): PurchaseResource
    {
        $this->authorize('update', $purchase);
        abort_unless($purchase->isDraft(), 422, "Cet achat est « {$purchase->status->label()} » : seuls les brouillons se fusionnent.");
        $ids = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:50'],
            'ids.*' => ['integer', 'distinct', Rule::notIn([$purchase->id]), Rule::exists('purchases', 'id')->whereNull('deleted_at')],
        ], [], ['ids' => 'achats', 'ids.*' => 'achat'])['ids'];

        $sources = Purchase::query()->whereIn('id', $ids)->get();
        foreach ($sources as $source) {
            $this->authorize('update', $source);
            abort_unless($source->isDraft(), 422, "{$source->number} est « {$source->status->label()} » : seuls les brouillons se fusionnent.");
            abort_unless($source->provider_id === $purchase->provider_id, 422, "{$source->number} n'est pas chez le même fournisseur.");
        }

        DB::transaction(function () use ($purchase, $sources) {
            $lines = $purchase->lines()->get();
            $position = (int) $lines->max('position');
            $notes = array_filter([$purchase->notes]);

            foreach ($sources as $source) {
                foreach ($source->lines()->get() as $line) {
                    $same = $lines->first(fn (PurchaseLine $l) => $line->quote_line_id
                        ? $l->quote_line_id === $line->quote_line_id
                        : ! $l->quote_line_id && $line->article_id && $l->article_id === $line->article_id && abs($l->unit_cost - $line->unit_cost) < 0.0001);
                    if ($same) {
                        $same->update(['quantity' => round($same->quantity + $line->quantity, 2)]);
                        $line->delete();
                    } else {
                        $line->forceFill(['purchase_id' => $purchase->id, 'position' => ++$position])->save();
                        $lines->push($line);
                    }
                }
                $source->notes()->update(['noteable_id' => $purchase->id]);
                $source->links()->update(['linkable_id' => $purchase->id]);
                $source->documents()->update(['documentable_id' => $purchase->id]);
                \App\Models\Comment::query()->where('commentable_type', $source->getMorphClass())->where('commentable_id', $source->id)
                    ->update(['commentable_id' => $purchase->id]);
                if (filled($source->notes)) {
                    $notes[] = "{$source->number} : {$source->notes}";
                }
                if (! $purchase->project_id && $source->project_id) {
                    $purchase->project_id = $source->project_id;
                }
                if (! $purchase->expected_at && $source->expected_at) {
                    $purchase->expected_at = $source->expected_at;
                }
                $source->delete();
            }

            $purchase->notes = $notes ? implode("\n\n", $notes) : null;
            $purchase->save();
            $purchase->recalculate();
        });

        return $this->full($purchase);
    }

    /** POST /api/v1/purchases/{id}/cancel — seulement si rien n'a été reçu ni payé. */
    public function cancel(Purchase $purchase): PurchaseResource
    {
        $this->authorize('order', $purchase);
        abort_unless(in_array($purchase->status, [PurchaseStatus::Draft, PurchaseStatus::PriceRequest, PurchaseStatus::Ordered], true), 422, "Cet achat est « {$purchase->status->label()} » : il ne s'annule plus.");
        abort_if($purchase->paid_amount > 0, 422, 'Des paiements sont enregistrés sur cet achat : supprimez-les avant de l\'annuler.');
        $purchase->forceFill(['status' => PurchaseStatus::Cancelled])->save();

        return $this->full($purchase);
    }

    /**
     * POST /api/v1/purchases/{id}/receive — `lines` : [{id, quantity}] (absent : tout le reste),
     * `received_at`, `note`, `update_costs` (oui par défaut : le prix payé devient celui de l'offre du fournisseur, et le coût des articles dont il est le principal),
     * `client_uuid` (mobile) : une réception déjà enregistrée n'est pas refaite.
     */
    public function receive(Request $request, Purchase $purchase): PurchaseResource
    {
        $this->authorize('receive', $purchase);
        $uuid = $request->validate(['client_uuid' => ['nullable', 'uuid']])['client_uuid'] ?? null;
        if ($uuid && PurchaseReception::query()->where('client_uuid', $uuid)->exists()) {
            return $this->full($purchase);
        }
        abort_unless($purchase->status->receivable(), 422, $purchase->isDraft()
            ? 'Commandez cet achat avant de le réceptionner.'
            : "Cet achat est « {$purchase->status->label()} » : rien à réceptionner.");
        $data = $request->validate([
            'lines' => ['sometimes', 'array'],
            'lines.*.id' => ['required', 'integer', 'distinct', Rule::exists('purchase_lines', 'id')->where('purchase_id', $purchase->id)],
            'lines.*.quantity' => ['required', 'numeric', 'min:0', 'max:9999999'],
            'received_at' => ['sometimes', 'date', 'before_or_equal:now'],
            'note' => ['nullable', 'string', 'max:2000'],
            'update_costs' => ['sometimes', 'boolean'],
        ], [], ['lines.*.quantity' => 'quantité reçue', 'received_at' => 'date de réception']);

        DB::transaction(function () use ($purchase, $data, $request, $uuid) {
            $lines = $purchase->lines()->lockForUpdate()->get()->keyBy('id');
            $wanted = isset($data['lines'])
                ? collect($data['lines'])->mapWithKeys(fn ($l) => [$l['id'] => (float) $l['quantity']])
                : $lines->mapWithKeys(fn (PurchaseLine $l) => [$l->id => $l->remaining()]);
            $wanted = $wanted->filter(fn ($q) => $q > 0);
            abort_if($wanted->isEmpty(), 422, 'Indiquez au moins une quantité reçue.');

            $over = $wanted->filter(fn ($q, $id) => $q > $lines[$id]->remaining() + 0.0001)
                ->map(fn ($q, $id) => $lines[$id]->designation.' (reste '.Stock::format($lines[$id]->remaining()).')');
            abort_if($over->isNotEmpty(), 422, 'Plus que commandé : '.$over->implode(' ; ').'.');

            $at = isset($data['received_at']) ? now()->parse($data['received_at']) : now();
            $updateCosts = $data['update_costs'] ?? true;
            $received = [];
            foreach ($wanted as $id => $qty) {
                $line = $lines[$id];
                $line->forceFill(['received_quantity' => round($line->received_quantity + $qty, 2)])->save();
                $received[] = ['purchase_line_id' => $line->id, 'article_id' => $line->article_id, 'designation' => $line->designation, 'quantity' => $qty];
                if ($line->article_id && $article = Article::withTrashed()->find($line->article_id)) {
                    Stock::move($article, $qty, StockMovementType::Purchase, $request->user(), [
                        'reason' => "Achat {$purchase->number}", 'source' => $purchase, 'unit_cost' => $line->unit_cost,
                        'project_id' => $purchase->project_id, 'moved_at' => $at,
                    ]);
                    // Dernier prix payé à ce fournisseur ; le coût de l'article ne suit que son fournisseur principal
                    ArticleOffers::recordPurchase($article, (int) $purchase->provider_id, (float) $line->unit_cost, $at, $updateCosts);
                }
            }

            $purchase->receptions()->create(['client_uuid' => $uuid, 'received_at' => $at, 'lines' => $received, 'note' => $data['note'] ?? null, 'received_by' => $request->user()->id]);
            $complete = $purchase->lines()->get()->every(fn (PurchaseLine $l) => $l->remaining() <= 0);
            $purchase->forceFill([
                'status' => $complete ? PurchaseStatus::Received : PurchaseStatus::PartiallyReceived,
                'received_at' => $complete ? $at : null,
            ])->save();
        });

        return $this->full($purchase);
    }

    public function destroy(Purchase $purchase): JsonResponse
    {
        $this->authorize('delete', $purchase);
        $purchase->delete();

        return response()->json(['message' => 'Brouillon d\'achat supprimé.']);
    }

    /**
     * GET /api/v1/purchases/{id}/pdf — bon de commande (montants : costs.view) ;
     * `document=price_request` : demande de prix, sans prix.
     */
    public function pdf(Request $request, Purchase $purchase): Response
    {
        $this->authorize('view', $purchase);
        if ($request->query('document') === 'price_request') {
            abort_unless($purchase->price_request_number, 422, "Cet achat n'a pas de demande de prix.");
            $pdf = QuotePdf::priceRequest($purchase);
            $name = PdfName::priceRequest($purchase->loadMissing(['provider', 'project']));
        } else {
            abort_unless($request->user()->can('costs.view'), 403, "Vous n'avez pas accès aux prix d'achat.");
            $pdf = QuotePdf::purchaseOrder($purchase);
            $name = PdfName::purchase($purchase->loadMissing('provider'));
        }

        return $request->boolean('inline') ? $pdf->stream($name) : $pdf->download($name);
    }

    /**
     * GET /api/v1/purchases/{id}/email-draft?document=price_request|purchase_order — e-mail proposé au fournisseur :
     * adresse du fournisseur, objet, texte, signatures de l'expéditeur.
     */
    public function emailDraft(Request $request, Purchase $purchase): JsonResponse
    {
        $this->authorize('order', $purchase);
        $document = $this->mailDocument($request, $purchase);
        $provider = $purchase->provider;
        $projects = MailProjects::named($purchase->project?->name);
        $draft = $document === 'price_request'
            ? DocumentMailer::draft(null, $request->user(), $projects->subject("Demande de prix {$purchase->price_request_number}", $purchase->title),
                "Bonjour,\n\nPourriez-vous nous faire parvenir vos meilleurs prix et délais de livraison pour les articles de la demande de prix ci-jointe ({$purchase->price_request_number}){$projects->text()} ?\n\nMerci d'avance.")
            : DocumentMailer::draft(null, $request->user(), $projects->subject("Bon de commande {$purchase->number}", $purchase->title),
                "Bonjour,\n\nVeuillez trouver ci-joint notre bon de commande {$purchase->number}{$projects->text()}"
                    .($purchase->expected_at ? ", pour une livraison souhaitée le {$purchase->expected_at->format('d/m/Y')}" : '')
                    .".\n\nMerci de nous confirmer sa bonne réception et le délai de livraison.");
        $draft['suggestions'] = collect([$provider?->email])->filter()
            ->map(fn ($email) => ['email' => $email, 'name' => $provider->contact_name ?: $provider->name, 'label' => $provider->name])->values();

        return response()->json(['data' => $draft]);
    }

    /** POST /api/v1/purchases/{id}/send — `document` (price_request | purchase_order), `to`, `cc`, `subject`, `message`, `signature_id` : envoi au fournisseur, PDF joint. */
    public function send(Request $request, Purchase $purchase): PurchaseResource
    {
        $this->authorize('order', $purchase);
        $document = $this->mailDocument($request, $purchase);
        $data = DocumentMailer::validate($request);
        $purchase->loadMissing(['provider', 'project']);
        $files = $document === 'price_request'
            ? [['name' => PdfName::priceRequest($purchase), 'data' => QuotePdf::priceRequest($purchase)->output()]]
            : [['name' => PdfName::purchase($purchase), 'data' => QuotePdf::purchaseOrder($purchase)->output()]];

        DocumentMailer::send($purchase, $data, $files, $request->user(),
            $document === 'price_request' ? "Demande de prix {$purchase->price_request_number}" : "Bon de commande {$purchase->number}");

        return $this->full($purchase);
    }

    /**
     * POST /api/v1/purchases/{id}/payments — règlement au fournisseur : `amount` (au plus le reste à payer),
     * `paid_at` (aujourd'hui par défaut), `method`, `reference`, `note`, `client_uuid`.
     */
    public function addPayment(Request $request, Purchase $purchase): PurchaseResource
    {
        $this->authorize('pay', $purchase);
        abort_unless($purchase->status->payable(), 422, $purchase->status === PurchaseStatus::Cancelled
            ? 'Cet achat est annulé.'
            : 'Commandez cet achat avant d\'enregistrer un paiement.');
        if ($request->filled('client_uuid') && PurchasePayment::withTrashed()->where('client_uuid', $request->string('client_uuid'))->exists()) {
            return $this->full($purchase);
        }
        $remaining = $purchase->remainingAmount();
        abort_if($remaining <= 0, 422, 'Cet achat est déjà entièrement payé.');
        $data = $request->validate([
            'client_uuid' => ['nullable', 'uuid'],
            'amount' => ['required', 'integer', 'min:1', 'max:'.$remaining],
            'paid_at' => ['sometimes', 'date', 'before_or_equal:today'],
            'method' => ['required', new Enum(PaymentMethod::class)],
            'reference' => ['nullable', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:2000'],
        ], ['amount.max' => 'Le paiement dépasse le reste à payer (:max).'], [
            'amount' => 'montant', 'paid_at' => 'date', 'method' => 'mode de paiement', 'reference' => 'référence',
        ]);

        $payment = new PurchasePayment([...$data, 'paid_at' => $data['paid_at'] ?? now()->toDateString()]);
        $payment->created_by = $request->user()->id;
        $purchase->payments()->save($payment);
        $purchase->refreshPayments();

        return $this->full($purchase);
    }

    public function removePayment(PurchasePayment $payment): PurchaseResource
    {
        $purchase = Purchase::withTrashed()->findOrFail($payment->purchase_id);
        $this->authorize('pay', $purchase);
        $payment->delete();
        $purchase->refreshPayments();

        return $this->full($purchase);
    }

    private function mailDocument(Request $request, Purchase $purchase): string
    {
        $document = $request->input('document', $purchase->status === PurchaseStatus::PriceRequest ? 'price_request' : 'purchase_order');
        abort_unless(in_array($document, ['price_request', 'purchase_order'], true), 422, 'Document inconnu.');
        if ($document === 'price_request') {
            abort_unless($purchase->price_request_number, 422, "Cet achat n'a pas de demande de prix.");
        } else {
            abort_if($purchase->isEditable() || $purchase->status === PurchaseStatus::Cancelled, 422, 'Commandez cet achat avant d\'envoyer le bon de commande.');
            abort_unless($request->user()->can('costs.view'), 403, "Vous n'avez pas accès aux prix d'achat.");
        }

        return $document;
    }

    /**
     * Ligne choisie dans le stock : désignation, unité, puis référence et prix chez le fournisseur de l'achat
     * (son offre, sinon la référence et le coût de l'article), sauf ce qui est envoyé.
     */
    private function fromArticle(array $line, Request $request, ?int $providerId): array
    {
        if (empty($line['article_id'])) {
            return $line;
        }
        $article = Article::findOrFail($line['article_id']);
        $offer = ArticleOffers::forPurchase($article, $providerId);

        return [
            'designation' => $article->designation,
            'reference' => $offer['reference'],
            'unit' => $article->unit,
            ...($request->user()->can('costs.view') ? ['unit_cost' => $offer['unit_cost']] : []),
            ...$line,
        ];
    }

    private function ensureCanSetCosts(Request $request, array $lines): void
    {
        $withCost = collect($lines)->contains(fn ($l) => array_key_exists('unit_cost', $l));
        abort_if($withCost && ! $request->user()->can('costs.view'), 403, "Vous ne pouvez pas saisir les prix d'achat : le comptable les complétera.");
    }

    private function ensureEditable(Purchase $purchase): void
    {
        abort_unless($purchase->isEditable(), 422, "Cet achat est « {$purchase->status->label()} » : ses lignes ne se modifient plus.");
    }

    private function headerRules(): array
    {
        return [
            'project_id' => ['sometimes', 'nullable', 'integer', Rule::exists('projects', 'id')->whereNull('deleted_at')],
            'title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'expected_at' => ['sometimes', 'nullable', 'date'],
            'tax_mode' => ['sometimes', Rule::in(['vat', 'none'])],
            'notes' => ['sometimes', 'nullable', 'string', 'max:10000'],
        ];
    }

    private function lineRules(string $prefix, bool $creating): array
    {
        return [
            "{$prefix}article_id" => ['sometimes', 'nullable', 'integer', Rule::exists('articles', 'id')->whereNull('deleted_at')],
            "{$prefix}designation" => [$creating ? "required_without:{$prefix}article_id" : 'sometimes', 'string', 'max:255'],
            "{$prefix}reference" => ['sometimes', 'nullable', 'string', 'max:2000'],
            "{$prefix}unit" => ['sometimes', 'nullable', 'string', 'max:20'],
            "{$prefix}quantity" => [$creating ? 'required' : 'sometimes', 'numeric', 'min:0.01', 'max:9999999'],
            "{$prefix}unit_cost" => ['sometimes', 'numeric', 'min:0', 'max:999999999999'],
        ];
    }

    private function attributes(): array
    {
        return [
            'provider_id' => 'fournisseur', 'project_id' => 'projet', 'title' => 'objet', 'expected_at' => 'date de livraison prévue',
            'ordered_at' => 'date de commande', 'tax_mode' => 'taxe', 'designation' => 'désignation', 'quantity' => 'quantité',
            'unit_cost' => "prix d'achat", 'lines.*.designation' => 'désignation', 'lines.*.quantity' => 'quantité',
        ];
    }

    private function full(Purchase $purchase): PurchaseResource
    {
        return new PurchaseResource($purchase->refresh()->load(self::FULL));
    }
}
