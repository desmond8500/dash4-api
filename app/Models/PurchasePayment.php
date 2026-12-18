<?php

namespace App\Models;

use App\Enums\PaymentMethod;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/** Règlement d'un achat au fournisseur (plusieurs par achat). Compté en sortie dans le bilan. */
#[Fillable(['client_uuid', 'amount', 'paid_at', 'method', 'reference', 'note'])]
class PurchasePayment extends Model
{
    use LogsActivity, SoftDeletes;

    protected function casts(): array
    {
        return ['amount' => 'integer', 'paid_at' => 'date', 'method' => PaymentMethod::class];
    }

    public function purchase(): BelongsTo
    {
        return $this->belongsTo(Purchase::class)->withTrashed();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logOnly(['amount', 'paid_at', 'method', 'reference'])
            ->logOnlyDirty()->dontLogEmptyChanges()->useLogName('purchases');
    }
}
