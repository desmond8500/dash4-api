<?php

namespace App\Enums;

/** Paiement d'un achat au fournisseur. */
enum PurchasePaymentStatus: string
{
    case Unpaid = 'unpaid';
    case Partial = 'partial';
    case Paid = 'paid';

    public function label(): string
    {
        return match ($this) {
            self::Unpaid => 'Non payé',
            self::Partial => 'Payé en partie',
            self::Paid => 'Payé',
        };
    }
}
