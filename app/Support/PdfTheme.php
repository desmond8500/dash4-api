<?php

namespace App\Support;

/**
 * Couleur de chaque type de PDF, pour reconnaître un document d'un coup d'œil (titre, filets de
 * l'en-tête et du pied, en-têtes de tableau, sections, total). Les teintes claires en sont dérivées.
 */
final class PdfTheme
{
    public const COLORS = [
        'quote' => '#0a64e6',            // Devis : bleu
        'grouped_quote' => '#1e3a8a',    // Devis groupé : bleu marine
        'quote_quantities' => '#0284c7', // Quantitatif : bleu ciel
        'proposal' => '#219c90',         // Proposition technique : vert d'eau
        'invoice' => '#16a34a',          // Facture : vert
        'deposit' => '#ea580c',          // Facture d'acompte : orange
        'credit_note' => '#dc2626',      // Avoir : rouge
        'delivery_note' => '#7c3aed',    // Bordereau de livraison / travaux : violet
        'purchase_order' => '#a16207',   // Bon de commande fournisseur : ambre
        'journal' => '#db2777',          // Rapport d'intervention : rose
        'reception_report' => '#4f46e5', // PV de réception : indigo
        'contract' => '#334155',         // Contrat : ardoise
        'doe' => '#65a30d',              // DOE : vert pomme
        'project_summary' => '#0891b2',  // Synthèse de projet : cyan
        'internship' => '#0d9488',       // Rapport et attestation de stage : sarcelle
    ];

    public const DEFAULT = '#0a64e6';

    /** @return array{main: string, light: string, pale: string, border: string, dark: string} */
    public static function for(?string $type): array
    {
        $main = self::COLORS[$type] ?? self::DEFAULT;

        return [
            'main' => $main,
            'light' => self::mix($main, '#ffffff', 0.80),  // fond des sections
            'pale' => self::mix($main, '#ffffff', 0.90),   // fond des totaux
            'border' => self::mix($main, '#ffffff', 0.55), // bordures claires
            'dark' => self::mix($main, '#000000', 0.45),   // texte des sections
        ];
    }

    /** Mélange $color avec $with dans la proportion $ratio (0 : $color, 1 : $with). */
    public static function mix(string $color, string $with, float $ratio): string
    {
        $a = sscanf(ltrim($color, '#'), '%02x%02x%02x');
        $b = sscanf(ltrim($with, '#'), '%02x%02x%02x');

        return sprintf('#%02x%02x%02x', ...array_map(fn ($i) => (int) round($a[$i] + ($b[$i] - $a[$i]) * $ratio), [0, 1, 2]));
    }
}
