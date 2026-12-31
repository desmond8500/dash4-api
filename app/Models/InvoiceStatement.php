<?php

namespace App\Models;

use App\Enums\InvoiceStatus;
use App\Models\Concerns\HasAttachments;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Relevé de factures : des factures émises d'un client dans un seul document. Ses montants sont ceux de ses
 * factures au moment où on le lit ; les paiements sont enregistrés sur les factures, jamais sur le relevé.
 */
#[Fillable(['client_uuid', 'client_id', 'title', 'notes', 'issued_at'])]
class InvoiceStatement extends Model
{
    use HasAttachments, SoftDeletes;

    protected function casts(): array
    {
        return ['issued_at' => 'date'];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class)->withTrashed();
    }

    /** Dans l'ordre choisi à la main (`position`), sinon de la plus ancienne à la plus récente. */
    public function invoices(): BelongsToMany
    {
        return $this->belongsToMany(Invoice::class, 'invoice_statement_items')->withPivot('position')
            ->orderBy('invoice_statement_items.position')->orderBy('invoices.issued_at')->orderBy('invoices.id');
    }

    /** De la plus ancienne à la plus récente, quel que soit l'ordre choisi : règlements et acomptes. */
    public function invoicesByDate(): BelongsToMany
    {
        return $this->belongsToMany(Invoice::class, 'invoice_statement_items')->orderBy('invoices.issued_at')->orderBy('invoices.id');
    }

    public function emails(): HasMany
    {
        return $this->hasMany(QuoteEmail::class)->latest('sent_at');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function hasManualOrder(): bool
    {
        return $this->invoices->contains(fn (Invoice $i) => $i->pivot->position !== null);
    }

    /** @return \Illuminate\Support\Collection<int, Invoice> factures qui comptent (une facture annulée reste listée, sans montant) */
    public function countedInvoices(): \Illuminate\Support\Collection
    {
        return $this->invoices->filter(fn (Invoice $i) => $i->status !== InvoiceStatus::Cancelled)->values();
    }

    /** @return array{total: int, paid: int, deposits: int, credited: int, remaining: int} `deposits` : acomptes, compris dans `paid` */
    public function totals(): array
    {
        $this->loadMissing('invoices.depositPayments');
        $invoices = $this->countedInvoices();

        return [
            'total' => (int) $invoices->sum('total'),
            'paid' => (int) $invoices->sum('paid_amount'),
            'deposits' => (int) $invoices->sum(fn (Invoice $i) => $i->depositPayments->sum('amount')),
            'credited' => (int) $invoices->sum('credited_amount'),
            'remaining' => (int) $invoices->sum(fn (Invoice $i) => $i->remainingAmount()),
        ];
    }
}
