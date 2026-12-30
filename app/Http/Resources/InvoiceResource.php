<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Invoice — réservé à invoices.view (jamais un technicien). */
class InvoiceResource extends JsonResource
{
    private ?int $deductible = null;

    /** Sur la fiche : acomptes payés sur le devis, à déduire de cette facture. */
    public function withDeductible(int $amount): static
    {
        $this->deductible = $amount;

        return $this;
    }

    public function toArray(Request $request): array
    {
        $user = $request->user();

        return [
            'id' => $this->id,
            'client_uuid' => $this->client_uuid,
            'number' => $this->number,
            'title' => $this->title,
            'status' => ['value' => $this->status->value, 'label' => $this->status->label()],
            'scope' => ['value' => $this->scope->value, 'label' => $this->scope->label()],
            'percent' => $this->percent,
            'quote_id' => $this->quote_id,
            'quote' => $this->whenLoaded('quote', fn () => $this->quote ? ['id' => $this->quote->id, 'number' => $this->quote->number, 'title' => $this->quote->title, 'total' => $this->quote->total] : null),
            // Facture groupée, sur la fiche : les devis facturés
            'quotes' => $this->whenLoaded('lines', fn () => $this->lines->filter(fn ($l) => $l->source_quote_id && $l->sourceQuote)
                ->unique('source_quote_id')->map(fn ($l) => ['id' => $l->sourceQuote->id, 'number' => $l->sourceQuote->number, 'title' => $l->sourceQuote->title])->values()),
            'statements' => $this->whenLoaded('statements', fn () => $this->statements->map(fn ($s) => ['id' => $s->id, 'number' => $s->number])->values()),
            'quote_deposit_id' => $this->quote_deposit_id,
            // Montré dans l'espace client
            'client_visible' => (bool) $this->client_visible,
            'client_id' => $this->client_id,
            'client' => $this->whenLoaded('client', fn () => $this->client ? ['id' => $this->client->id, 'name' => $this->client->name] : null),
            'project_id' => $this->project_id,
            'project' => $this->whenLoaded('project', fn () => $this->project ? ['id' => $this->project->id, 'name' => $this->project->name] : null),
            'issued_at' => $this->issued_at?->toDateString(),
            'due_at' => $this->due_at?->toDateString(),
            'is_overdue' => $this->isOverdue(),
            'introduction' => $this->introduction,
            'payment_terms' => $this->payment_terms,
            'notes' => $this->notes,
            'tax_mode' => ['value' => $this->tax_mode->value, 'label' => $this->tax_mode->label()],
            'vat_rate' => $this->vat_rate,
            'brs_rate' => $this->brs_rate,
            'bank_account_id' => $this->bank_account_id,
            'bank_account' => $this->whenLoaded('bankAccount', fn () => $this->bankAccount ? ['id' => $this->bankAccount->id, 'bank_name' => $this->bankAccount->bank_name, 'label' => $this->bankAccount->label] : null),
            'show_signature' => $this->show_signature,
            'subtotal' => $this->subtotal,
            'tax_amount' => $this->tax_amount,
            'total' => $this->total,
            'paid_amount' => $this->paid_amount,
            // Acomptes du devis déduits (compris dans `paid_amount`)
            'deposits_amount' => $this->whenLoaded('depositPayments', fn () => (int) $this->depositPayments->sum('amount'),
                fn () => $this->relationLoaded('payments') ? (int) $this->payments->whereNotNull('quote_deposit_id')->sum('amount') : new \Illuminate\Http\Resources\MissingValue),
            'deductible_deposits' => $this->when($this->deductible !== null, $this->deductible),
            'credited_amount' => (int) $this->credited_amount,
            'remaining_amount' => $this->remainingAmount(),
            'creditable_amount' => $this->creditableAmount(),
            'paid_at' => $this->paid_at?->toIso8601String(),
            'lines' => $this->whenLoaded('lines', fn () => $this->lines->map(fn ($l) => $l->only(['id', 'position', 'designation', 'reference', 'unit', 'quantity', 'unit_price', 'line_total', 'source_quote_id']))->values()),
            'payments' => $this->whenLoaded('payments', fn () => $this->payments->map(fn ($p) => [
                'id' => $p->id,
                'amount' => $p->amount,
                'paid_at' => $p->paid_at?->toDateString(),
                'method' => ['value' => $p->method->value, 'label' => $p->methodLabel()],
                'quote_deposit_id' => $p->quote_deposit_id,
                'reference' => $p->reference,
                'note' => $p->note,
                'creator' => AttachmentResources::author($p->creator),
            ])->values()),
            'emails' => $this->whenLoaded('emails', fn () => $this->emails->map(fn ($m) => [
                'id' => $m->id, 'to' => $m->to, 'cc' => $m->cc ?? [], 'subject' => $m->subject,
                'attachments' => $m->attachments ?? [], 'sent_at' => $m->sent_at?->toIso8601String(),
                'sender' => AttachmentResources::author($m->sender),
            ])->values()),
            'credit_notes' => $this->whenLoaded('creditNotes', fn () => $this->creditNotes->map(fn ($n) => [
                'id' => $n->id, 'number' => $n->number, 'amount' => $n->amount, 'reason' => $n->reason,
                'issued_at' => $n->issued_at?->toDateString(), 'creator' => AttachmentResources::author($n->creator),
            ])->values()),
            'reminders' => $this->whenLoaded('reminders', fn () => $this->reminders->map(fn ($r) => [
                'id' => $r->id, 'level' => $r->level, 'automatic' => $r->automatic,
                'sent_at' => $r->sent_at?->toIso8601String(), 'sender' => AttachmentResources::author($r->sender),
            ])->values()),
            'creator' => $this->whenLoaded('creator', fn () => AttachmentResources::author($this->creator)),
            'issuer' => $this->whenLoaded('issuer', fn () => AttachmentResources::author($this->issuer)),
            'can' => [
                'update' => (bool) $user?->can('update', $this->resource),
                'edit' => $this->isDraft() && (bool) $user?->can('update', $this->resource),
                'issue' => (bool) $user?->can('issue', $this->resource),
                'delete' => (bool) $user?->can('delete', $this->resource),
            ],
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'deleted_at' => $this->deleted_at?->toIso8601String(),
        ];
    }
}
