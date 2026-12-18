<?php

namespace App\Enums;

enum PurchaseStatus: string
{
    case Draft = 'draft';
    case PriceRequest = 'price_request';
    case Ordered = 'ordered';
    case PartiallyReceived = 'partially_received';
    case Received = 'received';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Brouillon',
            self::PriceRequest => 'Demande de prix',
            self::Ordered => 'Commandé',
            self::PartiallyReceived => 'Reçu en partie',
            self::Received => 'Reçu',
            self::Cancelled => 'Annulé',
        };
    }

    /** Lignes et en-tête modifiables : brouillon, ou demande de prix (on y saisit les prix reçus). */
    public function editable(): bool
    {
        return $this === self::Draft || $this === self::PriceRequest;
    }

    /** Commandé : on peut enregistrer des paiements au fournisseur. */
    public function payable(): bool
    {
        return in_array($this, [self::Ordered, self::PartiallyReceived, self::Received], true);
    }

    public function receivable(): bool
    {
        return $this === self::Ordered || $this === self::PartiallyReceived;
    }
}
