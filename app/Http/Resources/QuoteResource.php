<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Models\Quote
 * Montants : prices.view ; coûts et marge : costs.view (jamais pour un technicien).
 */
class QuoteResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = $request->user();
        $prices = (bool) $user?->can('prices.view');
        $costs = (bool) $user?->can('costs.view');
        $net = $this->subtotal - $this->discount_amount;

        return [
            'id' => $this->id,
            'client_uuid' => $this->client_uuid,
            'number' => $this->number,
            'title' => $this->title,
            'status' => ['value' => $this->status->value, 'label' => $this->status->label()],
            // Devis groupé : regroupe de petits devis du client pour les facturer en une fois
            'kind' => ['value' => $this->kind->value, 'label' => $this->kind->label()],
            'group_quote_id' => $this->group_quote_id,
            'group_quote' => $this->whenLoaded('groupQuote', fn () => $this->groupQuote
                ? ['id' => $this->groupQuote->id, 'number' => $this->groupQuote->number, 'title' => $this->groupQuote->title, 'status' => $this->groupQuote->status->value]
                : null),
            'grouped_quotes' => $this->when($this->isGrouped() && $this->relationLoaded('groupedQuotes'), fn () => $this->groupedQuotes->map(fn ($q) => [
                'id' => $q->id,
                'number' => $q->number,
                'title' => $q->title,
                'issued_at' => $q->issued_at?->toDateString(),
                'status' => ['value' => $q->status->value, 'label' => $q->status->label()],
                'project' => $q->project ? ['id' => $q->project->id, 'name' => $q->project->name] : null,
                ...($prices ? ['net_amount' => $q->subtotal - $q->discount_amount, 'total' => $q->total] : []),
            ])->values()),
            'client_id' => $this->client_id,
            // Nom propre au devis (null : celui de la fiche client)
            'client_name' => $this->client_name,
            'client' => $this->whenLoaded('client', fn () => $this->client ? ['id' => $this->client->id, 'name' => $this->client->name] : null),
            'project_id' => $this->project_id,
            'project' => $this->whenLoaded('project', fn () => $this->project ? ['id' => $this->project->id, 'name' => $this->project->name] : null),
            'introduction' => $this->introduction,
            'payment_terms' => $this->payment_terms,
            'notes' => $this->notes,
            'issued_at' => $this->issued_at?->toDateString(),
            'valid_until' => $this->valid_until?->toDateString(),
            'tax_mode' => ['value' => $this->tax_mode->value, 'label' => $this->tax_mode->label()],
            'vat_rate' => $this->vat_rate,
            'brs_rate' => $this->brs_rate,
            'discount_rate' => $this->discount_rate,
            'bank_account_id' => $this->bank_account_id,
            'bank_account' => $this->whenLoaded('bankAccount', fn () => $this->bankAccount
                ? ['id' => $this->bankAccount->id, 'bank_name' => $this->bankAccount->bank_name, 'label' => $this->bankAccount->label]
                : null),
            'show_signature' => $this->show_signature,
            'is_neutral' => $this->is_neutral,
            'is_favorite' => $this->is_favorite,
            $this->mergeWhen($prices, fn () => [
                'subtotal' => $this->subtotal,
                'discount_amount' => $this->discount_amount,
                'net_amount' => $net,
                'tax_amount' => $this->tax_amount,
                'total' => $this->total,
            ]),
            $this->mergeWhen($costs, fn () => [
                'cost_total' => $this->cost_total,
                'margin' => (int) round($net - $this->cost_total),
                'margin_rate' => $net > 0 ? round(($net - $this->cost_total) / $net * 100, 1) : null,
            ]),
            'sections' => $this->whenLoaded('sections', fn () => $this->sections->map(fn ($s) => [
                'id' => $s->id,
                'title' => $s->title,
                'position' => $s->position,
                'is_visible' => $s->is_visible,
                'proposal' => $s->proposal,
                ...($prices ? ['subtotal' => (int) $s->lines->sum('line_total')] : []),
                'lines' => QuoteLineResource::collection($s->lines)->resolve($request),
            ])->values()),
            'proposal_options' => $this->proposalOptions(),
            // Acomptes : prices.view
            $this->mergeWhen($prices && $this->relationLoaded('deposits'), fn () => [
                'deposits' => $this->deposits->map(fn ($d) => [
                    'id' => $d->id,
                    'label' => $d->label,
                    'description' => $d->description,
                    'amount' => $d->amount,
                    'due_date' => $d->due_date?->toDateString(),
                    'is_paid' => $d->is_paid,
                    'paid_at' => $d->paid_at?->toDateString(),
                    'show_on_pdf' => $d->show_on_pdf,
                ])->values(),
                'deposits_total' => (int) $this->deposits->sum('amount'),
                'deposits_paid' => (int) $this->deposits->where('is_paid', true)->sum('amount'),
                'remaining_amount' => $this->total - (int) $this->deposits->where('is_paid', true)->sum('amount'),
            ]),
            // Dépenses réelles et marge réelle : costs.view
            $this->mergeWhen($costs && $this->relationLoaded('expenses'), fn () => [
                'expenses' => $this->expenses->map(fn ($e) => [
                    'id' => $e->id,
                    'label' => $e->label,
                    'description' => $e->description,
                    'amount' => $e->amount,
                    'spent_at' => $e->spent_at?->toDateString(),
                    'is_paid' => $e->is_paid,
                    'status' => ['value' => $e->status->value, 'label' => $e->status->label()],
                    'document' => $e->document ? ['id' => $e->document->id, 'name' => $e->document->name, 'download_path' => "documents/{$e->document->id}/download"] : null,
                    'creator' => AttachmentResources::author($e->creator),
                ])->values(),
                'expenses_total' => round((float) $this->expenses->sum('amount'), 2),
                'real_margin' => (int) round($net - (float) $this->expenses->sum('amount')),
            ]),
            // Factures du devis et reste à facturer (hors taxes) : prices.view
            $this->mergeWhen($prices && $this->relationLoaded('invoices'), fn () => [
                'invoices' => $this->invoices->map(fn ($i) => [
                    'id' => $i->id,
                    'number' => $i->number,
                    'title' => $i->title,
                    'status' => ['value' => $i->status->value, 'label' => $i->status->label()],
                    'subtotal' => $i->subtotal,
                    'total' => $i->total,
                    'paid_amount' => $i->paid_amount,
                    'quote_deposit_id' => $i->quote_deposit_id,
                    'grouped' => false,
                ])->concat($this->groupInvoiceLines->filter(fn ($l) => $l->invoice)->map(fn ($l) => [
                    'id' => $l->invoice->id,
                    'number' => $l->invoice->number,
                    'title' => $l->invoice->title,
                    'status' => ['value' => $l->invoice->status->value, 'label' => $l->invoice->status->label()],
                    // Facture groupée : la part de ce devis ; total et paiements de toute la facture
                    'subtotal' => $l->line_total,
                    'total' => $l->invoice->total,
                    'paid_amount' => $l->invoice->paid_amount,
                    'quote_deposit_id' => null,
                    'grouped' => true,
                ]))->values(),
                // Avoirs déduits : une facture annulée par avoir ne compte plus comme facturée
                'invoiced_net' => $invoiced = $this->invoicedNet(),
                'remaining_to_invoice' => max(0, $net - $invoiced),
            ]),
            'delivery_notes' => $this->whenLoaded('deliveryNotes', fn () => $this->deliveryNotes->map(fn ($n) => [
                'id' => $n->id,
                'number' => $n->number,
                'type' => ['value' => $n->type->value, 'label' => $n->type->label()],
                'title' => $n->title,
                'delivered_at' => $n->delivered_at?->toDateString(),
                'done' => $n->done,
                'todo' => $n->todo,
                'show_logo' => $n->show_logo,
                'stock_released_at' => $n->stock_released_at?->toIso8601String(),
                'lines' => $n->lines->map(fn ($l) => [...$l->only(['id', 'article_id', 'designation', 'reference', 'unit', 'quantity']), 'condition' => $l->condition ?? 'new'])->values(),
            ])->values()),
            'emails' => $this->whenLoaded('emails', fn () => $this->emails->map(fn ($m) => [
                'id' => $m->id,
                'to' => $m->to,
                'cc' => $m->cc ?? [],
                'subject' => $m->subject,
                'attachments' => $m->attachments ?? [],
                'sent_at' => $m->sent_at?->toIso8601String(),
                'sender' => AttachmentResources::author($m->sender),
            ])->values()),
            'sent_at' => $this->sent_at?->toIso8601String(),
            'decided_at' => $this->decided_at?->toIso8601String(),
            'signed_at' => $this->signed_at?->toIso8601String(),
            'signed_document_id' => $this->signed_document_id,
            'creator' => $this->whenLoaded('creator', fn () => AttachmentResources::author($this->creator)),
            'can' => [
                'update' => (bool) $user?->can('update', $this->resource),
                'validate' => (bool) $user?->can('validate', $this->resource),
                'delete' => (bool) $user?->can('delete', $this->resource),
                'export' => (bool) $user?->can('export', $this->resource),
                'edit_prices' => $costs,
            ],
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'deleted_at' => $this->deleted_at?->toIso8601String(),
        ];
    }
}
