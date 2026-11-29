<?php

namespace App\Enums;

/** Type de devis : ordinaire, ou groupé (regroupe plusieurs petits devis d'un client pour les facturer en une fois). */
enum QuoteKind: string
{
    case Standard = 'standard';
    case Grouped = 'grouped';

    public function label(): string
    {
        return match ($this) {
            self::Standard => 'Devis',
            self::Grouped => 'Devis groupé',
        };
    }
}
