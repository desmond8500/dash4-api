<?php

namespace App\Models;

use App\Enums\QuoteStatus;
use App\Enums\TaxMode;
use App\Models\Concerns\HasAttachments;
use App\Models\Concerns\HasLinkedContacts;
use App\Support\TaxCalculator;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

#[Fillable([
    'client_uuid', 'client_id', 'client_name', 'project_id', 'title', 'introduction', 'payment_terms', 'notes',
    'issued_at', 'valid_until', 'tax_mode', 'vat_rate', 'brs_rate', 'discount_rate',
    'bank_account_id', 'show_signature', 'is_neutral', 'is_favorite', 'proposal_options',
])]
class Quote extends Model
{
    use HasAttachments, HasFactory, HasLinkedContacts, LogsActivity, SoftDeletes;

    protected $attributes = [
        'status' => 'draft',
        'kind' => 'standard',
        'tax_mode' => 'vat',
        'vat_rate' => 18,
        'brs_rate' => 5,
        'discount_rate' => 0,
        'show_signature' => true,
        'is_neutral' => false,
        'is_favorite' => false,
        'subtotal' => 0,
        'discount_amount' => 0,
        'tax_amount' => 0,
        'total' => 0,
        'cost_total' => 0,
    ];

    protected static function booted(): void
    {
        // Devis supprimé : un devis groupé libère ses devis ; un devis regroupé quitte son devis groupé
        static::deleted(function (Quote $quote) {
            if ($quote->isGrouped()) {
                Quote::query()->where('group_quote_id', $quote->id)->update(['group_quote_id' => null]);
            }
            if ($quote->group_quote_id && $group = $quote->groupQuote) {
                $quote->forceFill(['group_quote_id' => null])->saveQuietly();
                \App\Support\GroupedQuotes::syncIfEditable($group);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'status' => QuoteStatus::class,
            'kind' => \App\Enums\QuoteKind::class,
            'tax_mode' => TaxMode::class,
            'issued_at' => 'date',
            'valid_until' => 'date',
            'vat_rate' => 'float',
            'brs_rate' => 'float',
            'discount_rate' => 'float',
            'cost_total' => 'float',
            'subtotal' => 'integer',
            'discount_amount' => 'integer',
            'tax_amount' => 'integer',
            'total' => 'integer',
            'show_signature' => 'boolean',
            'is_neutral' => 'boolean',
            'proposal_options' => 'array',
            'is_favorite' => 'boolean',
            'sent_at' => 'datetime',
            'decided_at' => 'datetime',
            'signed_at' => 'datetime',
        ];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class)->withTrashed();
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class)->withTrashed();
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class)->withTrashed();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function sections(): HasMany
    {
        return $this->hasMany(QuoteSection::class)->orderBy('position')->orderBy('id');
    }

    public function lines(): HasManyThrough
    {
        return $this->hasManyThrough(QuoteLine::class, QuoteSection::class);
    }

    /** Devis groupé qui contient ce devis. */
    public function groupQuote(): BelongsTo
    {
        return $this->belongsTo(Quote::class, 'group_quote_id');
    }

    /** Devis regroupés dans ce devis groupé. */
    public function groupedQuotes(): HasMany
    {
        return $this->hasMany(Quote::class, 'group_quote_id')->orderBy('issued_at')->orderBy('id');
    }

    public function isGrouped(): bool
    {
        return $this->kind === \App\Enums\QuoteKind::Grouped;
    }

    public function deposits(): HasMany
    {
        return $this->hasMany(QuoteDeposit::class)->orderBy('due_date')->orderBy('id');
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class)->where('status', '!=', 'rejected')->latest('spent_at')->orderByDesc('id');
    }

    public function deliveryNotes(): HasMany
    {
        return $this->hasMany(DeliveryNote::class)->latest('delivered_at')->orderByDesc('id');
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class)->orderBy('id');
    }

    /** Lignes de factures groupées (plusieurs devis) qui facturent ce devis. */
    public function groupInvoiceLines(): HasMany
    {
        return $this->hasMany(InvoiceLine::class, 'source_quote_id')->orderBy('id');
    }

    /** Lignes de factures groupées qui comptent : facture ni annulée, ni supprimée. */
    public function countedGroupLines(): \Illuminate\Support\Collection
    {
        return $this->groupInvoiceLines->filter(fn (InvoiceLine $l) => $l->invoice && $l->invoice->status !== \App\Enums\InvoiceStatus::Cancelled)->values();
    }

    /** Net hors taxes du devis, remise déduite. */
    public function netAmount(): int
    {
        return (int) $this->subtotal - (int) $this->discount_amount;
    }

    /** Hors taxes déjà facturé : factures du devis (non annulées) et sa part des factures groupées, avoirs déduits. */
    public function invoicedNet(): int
    {
        return (int) $this->invoices->filter(fn (Invoice $i) => $i->status !== \App\Enums\InvoiceStatus::Cancelled)->sum(fn (Invoice $i) => $i->netSubtotal())
            + (int) $this->countedGroupLines()->sum(fn (InvoiceLine $l) => $l->netTotal());
    }

    public function emails(): HasMany
    {
        return $this->hasMany(QuoteEmail::class)->latest('sent_at');
    }

    /** Nom du client imprimé sur les documents du devis : le nom propre au devis, sinon celui de la fiche. */
    public function clientDisplayName(): ?string
    {
        return $this->client_name ?: $this->client?->name;
    }

    /** Options de la proposition technique (ce qui apparaît sur son PDF). */
    public const PROPOSAL_DEFAULTS = [
        'show_logo' => true,
        'show_client' => true,
        'client_label' => null,
        'show_project' => true,
        'show_introduction' => true,
        'show_lines' => true,
        'show_prices' => false,
        'show_footer' => true,
    ];

    /** @return array<string, mixed> */
    public function proposalOptions(): array
    {
        return array_replace(self::PROPOSAL_DEFAULTS, array_intersect_key($this->proposal_options ?? [], self::PROPOSAL_DEFAULTS));
    }

    public function signedDocument(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'signed_document_id');
    }

    /** « Ses devis » : ceux qu'on a créés, ou ceux des projets dont on est chef de projet. */
    public function isOwnedBy(User $user): bool
    {
        return $this->created_by === $user->id
            || ($this->project_id !== null && $this->project?->manager_id === $user->id);
    }

    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->can('quotes.view')) {
            return $query;
        }

        if ($user->can('quotes.view.own') && ! $user->isTechnician()) {
            return $query->where(fn ($q) => $q->where('created_by', $user->id)
                ->orWhereHas('project', fn ($p) => $p->where('manager_id', $user->id)));
        }

        return $query->whereRaw('1 = 0');
    }

    /** Recalcule et enregistre les totaux à partir des lignes des sections visibles. */
    public function recalculate(): void
    {
        $lines = QuoteLine::query()
            ->whereIn('quote_section_id', $this->sections()->where('is_visible', true)->select('id'))
            ->get(['quantity', 'unit_cost', 'line_total']);

        $subtotal = (int) $lines->sum('line_total');
        $discount = (int) round($subtotal * $this->discount_rate / 100);
        $totals = TaxCalculator::totals($subtotal - $discount, $this->tax_mode, $this->vat_rate, $this->brs_rate);

        $this->forceFill([
            'subtotal' => $subtotal,
            'discount_amount' => $discount,
            'tax_amount' => $totals['tax'],
            'total' => $totals['total'],
            'cost_total' => round($lines->sum(fn ($l) => (float) $l->unit_cost * (float) $l->quantity), 2),
        ])->saveQuietly();
        $this->touch();

        // Un devis regroupé met à jour sa ligne dans le devis groupé
        if ($this->group_quote_id) {
            \App\Support\GroupedQuotes::syncIfEditable($this->groupQuote);
        }
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['number', 'client_id', 'project_id', 'title', 'status', 'tax_mode', 'discount_rate', 'total'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName('quotes');
    }
}
