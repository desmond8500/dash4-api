<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Http\Controllers\Controller;
use App\Http\Resources\InvoiceStatementResource;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\InvoiceStatement;
use App\Support\DepositDeductions;
use App\Support\DocumentMailer;
use App\Support\MailProjects;
use App\Support\DocumentNumber;
use App\Support\PdfName;
use App\Support\QuotePdf;
use App\Support\SyncQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Enum;
use Symfony\Component\HttpFoundation\Response;

/**
 * Relevés de factures : grouper des factures émises d'un client, les envoyer dans un seul document et
 * enregistrer un règlement global, réparti sur les factures de la plus ancienne à la plus récente.
 */
class InvoiceStatementController extends Controller
{
    private const FULL = ['client:id,name', 'invoices.project:id,name', 'invoices.depositPayments', 'emails.sender:id,firstname,lastname', 'creator:id,firstname,lastname'];

    private const PAYABLE = [InvoiceStatus::Issued, InvoiceStatus::PartiallyPaid];

    /** GET /api/v1/invoice-statements — `client_id`, `search` (numéro, titre, client). */
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', InvoiceStatement::class);
        $query = InvoiceStatement::query()->with(['client:id,name', 'invoices.depositPayments'])
            ->when($request->filled('client_id'), fn ($q) => $q->where('client_id', $request->integer('client_id')))
            ->when($request->filled('search'), function ($q) use ($request) {
                $term = '%'.$request->string('search').'%';
                $q->where(fn ($w) => $w->where('number', 'like', $term)->orWhere('title', 'like', $term)
                    ->orWhereHas('client', fn ($c) => $c->where('name', 'like', $term)));
            })
            ->latest('issued_at')->orderByDesc('id');

        return InvoiceStatementResource::collection($query->paginate(SyncQuery::perPage($request)));
    }

    /** POST /api/v1/invoice-statements — `invoice_ids` (factures émises, pas encore réglées, d'un même client), `title`, `notes` ; les acomptes déjà payés sur les devis sont déduits des factures, sauf `deduct_deposits=0`. */
    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', InvoiceStatement::class);
        $data = $request->validate([
            'client_uuid' => ['nullable', 'uuid'],
            'invoice_ids' => ['required', 'array', 'min:2', 'max:100'],
            'invoice_ids.*' => ['integer', 'distinct'],
            'title' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'deduct_deposits' => ['sometimes', 'boolean'],
        ], ['invoice_ids.min' => 'Choisissez au moins deux factures.', 'invoice_ids.required' => 'Choisissez les factures à grouper.'], ['title' => 'titre', 'notes' => 'texte']);

        if (! empty($data['client_uuid']) && $existing = InvoiceStatement::withTrashed()->where('client_uuid', $data['client_uuid'])->first()) {
            return $this->full($existing)->response()->setStatusCode(200);
        }

        $invoices = Invoice::query()->whereKey($data['invoice_ids'])->get();
        abort_if($invoices->count() !== count($data['invoice_ids']), 404, 'Facture introuvable.');
        $clientId = $invoices->first()->client_id;
        foreach ($invoices as $invoice) {
            $this->ensureGroupable($invoice, $clientId);
        }

        $statement = DB::transaction(function () use ($data, $invoices, $clientId, $request) {
            $statement = new InvoiceStatement([
                'client_uuid' => $data['client_uuid'] ?? null,
                'client_id' => $clientId,
                'title' => ($data['title'] ?? null) ?: 'Relevé de factures',
                'notes' => $data['notes'] ?? null,
                'issued_at' => now()->toDateString(),
            ]);
            $statement->number = DocumentNumber::next('statement', now());
            $statement->created_by = $request->user()->id;
            $statement->save();
            $statement->invoices()->attach($invoices->modelKeys());
            if ($data['deduct_deposits'] ?? true) {
                $statement->invoicesByDate()->get()->each(fn (Invoice $i) => DepositDeductions::apply($i, $request->user()));
            }

            return $statement;
        });

        return $this->full($statement)->response()->setStatusCode(201);
    }

    public function show(InvoiceStatement $invoiceStatement): InvoiceStatementResource
    {
        $this->authorize('view', $invoiceStatement);

        return $this->full($invoiceStatement);
    }

    /**
     * PATCH /api/v1/invoice-statements/{id} — `title`, `notes`, `issued_at`, `invoice_ids` (la liste complète des factures).
     * Une facture déjà dans le relevé peut y rester, même soldée ou annulée ; une facture ajoutée suit les règles de la création,
     * acomptes compris (`deduct_deposits=0` pour ne pas les déduire). Une facture retirée garde ses paiements.
     * `manual_order` (avec `invoice_ids`) : 1 garde l'ordre de la liste, 0 revient à l'ordre des dates ; sans lui, l'ordre ne change
     * pas et une facture ajoutée à un relevé ordonné à la main se met à la fin.
     */
    public function update(Request $request, InvoiceStatement $invoiceStatement): InvoiceStatementResource
    {
        $this->authorize('update', $invoiceStatement);
        $data = $request->validate([
            'title' => ['sometimes', 'string', 'max:255'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'issued_at' => ['sometimes', 'date'],
            'invoice_ids' => ['sometimes', 'array', 'min:2', 'max:100'],
            'invoice_ids.*' => ['integer', 'distinct'],
            'deduct_deposits' => ['sometimes', 'boolean'],
            'manual_order' => ['sometimes', 'boolean'],
        ], ['invoice_ids.min' => 'Un relevé garde au moins deux factures.'], ['title' => 'titre', 'notes' => 'texte', 'issued_at' => 'date']);

        DB::transaction(function () use ($invoiceStatement, $data, $request) {
            $invoiceStatement->update(Arr::only($data, ['title', 'notes', 'issued_at']));
            if (! isset($data['invoice_ids'])) {
                return;
            }

            // Verrou : deux modifications en même temps ne mélangent pas leurs listes
            InvoiceStatement::query()->whereKey($invoiceStatement->id)->lockForUpdate()->first();
            $before = $invoiceStatement->invoices()->get();
            $manual = $data['manual_order'] ?? $before->contains(fn (Invoice $i) => $i->pivot->position !== null);
            $addedIds = array_diff($data['invoice_ids'], $before->modelKeys());
            $added = Invoice::query()->whereKey($addedIds)->get();
            abort_if($added->count() !== count($addedIds), 404, 'Facture introuvable.');
            $added->each(fn (Invoice $i) => $this->ensureGroupable($i, $invoiceStatement->client_id));

            // Ordre demandé, ou ordre actuel suivi des factures ajoutées
            $ids = isset($data['manual_order']) ? $data['invoice_ids'] : [...array_intersect($before->modelKeys(), $data['invoice_ids']), ...$addedIds];
            $invoiceStatement->invoices()->sync(collect($ids)->values()->mapWithKeys(fn ($id, $i) => [$id => ['position' => $manual ? $i + 1 : null]])->all());
            if ($data['deduct_deposits'] ?? true) {
                $added->sortBy([['issued_at', 'asc'], ['id', 'asc']])->each(fn (Invoice $i) => DepositDeductions::apply($i, $request->user()));
            }
        });

        return $this->full($invoiceStatement);
    }

    public function destroy(InvoiceStatement $invoiceStatement): JsonResponse
    {
        $this->authorize('delete', $invoiceStatement);
        $invoiceStatement->delete();

        return response()->json(['message' => 'Relevé supprimé. Ses factures ne changent pas.']);
    }

    /** GET /api/v1/invoice-statements/{id}/pdf — `details=0` : la liste seule, sans les pages de chaque facture. */
    public function pdf(Request $request, InvoiceStatement $invoiceStatement): Response
    {
        $this->authorize('view', $invoiceStatement);
        $pdf = QuotePdf::statement($invoiceStatement, $request->boolean('details', true));
        $name = PdfName::statement($invoiceStatement);

        return $request->boolean('inline') ? $pdf->stream($name) : $pdf->download($name);
    }

    public function emailDraft(Request $request, InvoiceStatement $invoiceStatement): JsonResponse
    {
        $this->authorize('update', $invoiceStatement);
        $numbers = $invoiceStatement->countedInvoices()->pluck('number')->implode(', ');
        $totals = $invoiceStatement->totals();
        $remaining = number_format($totals['remaining'], 0, ',', ' ');
        $deposits = $totals['deposits'] > 0 ? ', acomptes de '.number_format($totals['deposits'], 0, ',', ' ').' F CFA déduits' : '';
        $projects = MailProjects::statement($invoiceStatement);
        $about = $projects->label() ? " ({$projects->label()})" : '';

        return response()->json(['data' => DocumentMailer::draft(
            $invoiceStatement->client,
            $request->user(),
            $projects->subject("Relevé de factures {$invoiceStatement->number}"),
            "Bonjour,\n\nVeuillez trouver ci-joint le relevé {$invoiceStatement->number}, qui regroupe nos factures {$numbers}{$about}.\n"
                ."Montant restant à régler : {$remaining} F CFA{$deposits}.\n\n"
                .'Nous restons à votre disposition pour toute question.',
        )]);
    }

    /** POST /api/v1/invoice-statements/{id}/send — comme les autres envois ; le relevé, avec le détail des factures, est joint. */
    public function send(Request $request, InvoiceStatement $invoiceStatement): InvoiceStatementResource
    {
        $this->authorize('update', $invoiceStatement);
        $data = DocumentMailer::validate($request);
        $files = [['name' => PdfName::statement($invoiceStatement), 'data' => QuotePdf::statement($invoiceStatement)->output()]];
        DocumentMailer::send($invoiceStatement, $data, $files, $request->user(), "Relevé {$invoiceStatement->number}");

        return $this->full($invoiceStatement);
    }

    /**
     * POST /api/v1/invoice-statements/{id}/payments — `amount`, `paid_at`, `method`, `reference`, `note`.
     * Un règlement pour tout le relevé : un paiement par facture, de la plus ancienne à la plus récente.
     */
    public function addPayment(Request $request, InvoiceStatement $invoiceStatement): InvoiceStatementResource
    {
        $this->authorize('update', $invoiceStatement);
        $data = $request->validate([
            'amount' => ['required', 'integer', 'min:1'],
            'paid_at' => ['sometimes', 'date'],
            'method' => ['required', new Enum(PaymentMethod::class)],
            'reference' => ['nullable', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:2000'],
        ], [], ['amount' => 'montant', 'paid_at' => 'date', 'method' => 'mode de paiement', 'reference' => 'référence']);

        DB::transaction(function () use ($invoiceStatement, $data, $request) {
            // Verrou : deux règlements en même temps ne dépassent pas le reste à payer
            $invoices = $invoiceStatement->invoicesByDate()->lockForUpdate()->get()->filter(fn (Invoice $i) => in_array($i->status, self::PAYABLE, true));
            $remaining = (int) $invoices->sum(fn (Invoice $i) => $i->remainingAmount());
            abort_if($data['amount'] > $remaining, 422, 'Le paiement dépasse le reste à payer du relevé ('.number_format($remaining, 0, ',', ' ').').');

            $left = $data['amount'];
            foreach ($invoices as $invoice) {
                $part = min($left, $invoice->remainingAmount());
                if ($part <= 0) {
                    continue;
                }
                $payment = new InvoicePayment([
                    'amount' => $part,
                    'paid_at' => $data['paid_at'] ?? now()->toDateString(),
                    'method' => $data['method'],
                    'reference' => $data['reference'] ?? null,
                    'note' => trim("Relevé {$invoiceStatement->number}. ".($data['note'] ?? '')),
                ]);
                $payment->created_by = $request->user()->id;
                $invoice->payments()->save($payment);
                $invoice->refreshPayments();
                $left -= $part;
            }
        });

        return $this->full($invoiceStatement);
    }

    /** POST /api/v1/invoice-statements/{id}/deduct-deposits — déduit des factures du relevé les acomptes déjà payés sur leurs devis. */
    public function deductDeposits(Request $request, InvoiceStatement $invoiceStatement): InvoiceStatementResource
    {
        $this->authorize('update', $invoiceStatement);
        $deducted = DB::transaction(fn () => $invoiceStatement->invoicesByDate()->get()->sum(fn (Invoice $i) => DepositDeductions::apply($i, $request->user())));
        abort_if($deducted === 0, 422, "Aucun acompte payé n'est à déduire des factures de ce relevé.");

        return $this->full($invoiceStatement);
    }

    private function ensureGroupable(Invoice $invoice, int $clientId): void
    {
        $name = $invoice->number ?? "« {$invoice->title} »";
        abort_if($invoice->client_id !== $clientId, 422, "La facture {$name} n'est pas du même client que les autres.");
        abort_unless(in_array($invoice->status, self::PAYABLE, true), 422, "La facture {$name} est « {$invoice->status->label()} » : seule une facture émise et non soldée se met dans un relevé.");
    }

    private function full(InvoiceStatement $statement): InvoiceStatementResource
    {
        $statement->refresh()->load(self::FULL);
        $taken = [];
        $deductible = (int) $statement->invoices->sum(function (Invoice $i) use (&$taken) {
            return DepositDeductions::plan($i, $taken)->sum('amount');
        });

        return (new InvoiceStatementResource($statement))->withDeductible($deductible);
    }
}
