<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\InvoiceStatement — réservé à invoices.view. */
class InvoiceStatementResource extends JsonResource
{
    private ?int $deductible = null;

    /** Sur la fiche : acomptes payés sur les devis, à déduire des factures du relevé. */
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
            'number' => $this->number,
            'title' => $this->title,
            'notes' => $this->notes,
            'issued_at' => $this->issued_at?->toDateString(),
            'client_id' => $this->client_id,
            'client' => $this->whenLoaded('client', fn () => $this->client ? ['id' => $this->client->id, 'name' => $this->client->name] : null),
            'invoices' => InvoiceResource::collection($this->whenLoaded('invoices')),
            $this->mergeWhen($this->relationLoaded('invoices'), function () {
                $totals = $this->totals();

                return [
                    'manual_order' => $this->hasManualOrder(),
                    'invoices_count' => $this->invoices->count(),
                    'total' => $totals['total'],
                    'paid_amount' => $totals['paid'],
                    'deposits_amount' => $totals['deposits'],
                    'credited_amount' => $totals['credited'],
                    'remaining_amount' => $totals['remaining'],
                ];
            }),
            'deductible_deposits' => $this->when($this->deductible !== null, $this->deductible),
            'emails' => $this->whenLoaded('emails', fn () => $this->emails->map(fn ($m) => [
                'id' => $m->id, 'to' => $m->to, 'cc' => $m->cc ?? [], 'subject' => $m->subject,
                'attachments' => $m->attachments ?? [], 'sent_at' => $m->sent_at?->toIso8601String(),
                'sender' => AttachmentResources::author($m->sender),
            ])->values()),
            'creator' => $this->whenLoaded('creator', fn () => AttachmentResources::author($this->creator)),
            'can' => [
                'update' => (bool) $user?->can('update', $this->resource),
                'delete' => (bool) $user?->can('delete', $this->resource),
            ],
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
