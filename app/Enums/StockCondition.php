<?php

namespace App\Enums;

/** État du matériel en stock : neuf, ou d'occasion (déposé d'un chantier, retourné, récupéré). */
enum StockCondition: string
{
    case New = 'new';
    case Used = 'used';

    public function label(): string
    {
        return match ($this) {
            self::New => 'Neuf',
            self::Used => 'Occasion',
        };
    }

    /** Colonne de l'article qui porte la quantité de cet état. */
    public function column(): string
    {
        return $this === self::Used ? 'used_quantity' : 'quantity';
    }
}
