<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Ligne de facture (prix de vente figé ; négatif pour une remise ou une déduction). */
#[Fillable(['position', 'designation', 'reference', 'unit', 'quantity', 'unit_price'])]
class InvoiceLine extends Model
{
    protected $attributes = ['position' => 0, 'quantity' => 1, 'unit_price' => 0, 'line_total' => 0];

    protected function casts(): array
    {
        return ['quantity' => 'float', 'unit_price' => 'integer', 'line_total' => 'integer'];
    }

    /** Null si la facture est à la corbeille. */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /** Facture groupée : le devis que facture cette ligne. */
    public function sourceQuote(): BelongsTo
    {
        return $this->belongsTo(Quote::class, 'source_quote_id')->withTrashed();
    }

    /** Montant hors taxes de la ligne, moins sa part des avoirs de la facture. */
    public function netTotal(): int
    {
        $invoice = $this->invoice;
        if (! $invoice || ! $invoice->subtotal) {
            return (int) $this->line_total;
        }

        return (int) round($this->line_total * $invoice->netSubtotal() / $invoice->subtotal);
    }

    protected static function booted(): void
    {
        static::saving(fn (InvoiceLine $line) => $line->line_total = (int) round($line->unit_price * $line->quantity));
    }
}
