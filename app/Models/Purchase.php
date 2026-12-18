<?php

namespace App\Models;

use App\Enums\PurchasePaymentStatus;
use App\Enums\PurchaseStatus;
use App\Enums\TaxMode;
use App\Models\Concerns\HasAttachments;
use App\Support\TaxCalculator;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/** Commande fournisseur (bon de commande BC-…). Montants hors taxes au coût d'achat. */
#[Fillable(['client_uuid', 'provider_id', 'project_id', 'title', 'expected_at', 'tax_mode', 'notes'])]
class Purchase extends Model
{
    use HasAttachments, LogsActivity, SoftDeletes;

    protected $attributes = ['status' => 'draft', 'payment_status' => 'unpaid', 'paid_amount' => 0, 'tax_mode' => 'none', 'subtotal' => 0, 'tax_amount' => 0, 'total' => 0];

    protected function casts(): array
    {
        return [
            'status' => PurchaseStatus::class,
            'payment_status' => PurchasePaymentStatus::class,
            'price_requested_at' => 'date',
            'paid_amount' => 'integer',
            'tax_mode' => TaxMode::class,
            'vat_rate' => 'float',
            'ordered_at' => 'date',
            'expected_at' => 'date',
            'received_at' => 'datetime',
            'subtotal' => 'integer',
            'tax_amount' => 'integer',
            'total' => 'integer',
        ];
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(Provider::class)->withTrashed();
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class)->withTrashed();
    }

    public function lines(): HasMany
    {
        return $this->hasMany(PurchaseLine::class)->orderBy('position')->orderBy('id');
    }

    public function receptions(): HasMany
    {
        return $this->hasMany(PurchaseReception::class)->latest('received_at')->orderByDesc('id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(PurchasePayment::class)->orderBy('paid_at')->orderBy('id');
    }

    /** E-mails envoyés au fournisseur (demande de prix, bon de commande). */
    public function emails(): HasMany
    {
        return $this->hasMany(QuoteEmail::class)->latest('sent_at');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isDraft(): bool
    {
        return $this->status === PurchaseStatus::Draft;
    }

    /** Brouillon ou demande de prix : lignes et en-tête modifiables. */
    public function isEditable(): bool
    {
        return $this->status->editable();
    }

    public function remainingAmount(): int
    {
        return max(0, (int) $this->total - (int) $this->paid_amount);
    }

    /** Recalcule le montant payé et le statut de paiement à partir des règlements. */
    public function refreshPayments(): void
    {
        $paid = (int) $this->payments()->sum('amount');
        $this->forceFill([
            'paid_amount' => $paid,
            'payment_status' => match (true) {
                $paid <= 0 => PurchasePaymentStatus::Unpaid,
                $paid >= (int) $this->total => PurchasePaymentStatus::Paid,
                default => PurchasePaymentStatus::Partial,
            },
        ])->save();
    }

    /** purchases.view : tous ; purchases.view.own : ceux qu'on a créés. */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return match (true) {
            $user->can('purchases.view') => $query,
            $user->can('purchases.view.own') => $query->where('created_by', $user->id),
            default => $query->whereRaw('1 = 0'),
        };
    }

    public function recalculate(): void
    {
        $totals = TaxCalculator::totals((int) $this->lines()->sum('line_total'), $this->tax_mode === TaxMode::Vat ? TaxMode::Vat : TaxMode::None, $this->vat_rate);
        $this->forceFill(['subtotal' => $totals['subtotal'], 'tax_amount' => $totals['tax'], 'total' => $totals['total']])->saveQuietly();
        if ($this->paid_amount > 0) {
            $this->refreshPayments();
        }
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logOnly(['number', 'price_request_number', 'status', 'provider_id', 'total', 'expected_at', 'payment_status'])
            ->logOnlyDirty()->dontLogEmptyChanges()->useLogName('purchases');
    }
}
