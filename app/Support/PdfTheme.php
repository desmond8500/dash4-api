<?php

namespace App\Support;

/**
 * Couleur de chaque type de PDF, pour reconnaître un document d'un coup d'œil (titre, filets de
 * l'en-tête et du pied, en-têtes de tableau, sections, total). Les teintes claires en sont dérivées.
 */
final class PdfTheme
{
    /**
     * Couleurs de la charte TYTO (visuels TYTO, décembre 2026) : devis en vert, facture en bleu,
     * rapport en orange, contrat en violet, bordereau en rouge, PV en turquoise ; les documents
     * voisins prennent une nuance de la même famille (devis groupé, quantitatif ; acompte).
     */
    public const COLORS = [
        'quote' => '#1a7c4a',            // Devis : vert TYTO
        'grouped_quote' => '#10462d',    // Devis groupé : vert foncé
        'quote_quantities' => '#4d8f2e', // Quantitatif : vert olive
        'proposal' => '#219c90',         // Proposition technique : vert d'eau
        'invoice' => '#0a64e6',          // Facture : bleu
        'deposit' => '#0284c7',          // Facture d'acompte : bleu ciel
        'statement' => '#1e40af',        // Relevé de factures : bleu foncé
        'credit_note' => '#db2777',      // Avoir : rose
        'delivery_note' => '#dc2626',    // Bordereau de livraison / travaux : rouge
        'purchase_order' => '#a16207',   // Bon de commande fournisseur : ambre
        'price_request' => '#b45309',    // Demande de prix au fournisseur : ambre foncé
        'journal' => '#ea580c',          // Rapport d'intervention : orange
        'reception_report' => '#0e9f9a', // PV de réception : turquoise
        'contract' => '#7c3aed',         // Contrat : violet
        'doe' => '#65a30d',              // DOE : vert pomme
        'synoptic' => '#0f766e',         // Synoptique de bâtiment : vert sarcelle
        'project_summary' => '#334155',  // Synthèse de projet : ardoise
        'internship' => '#4f46e5',       // Rapport et attestation de stage : indigo
    ];

    /** Or de la marque TYTO : filet du pied de page de tous les documents. */
    public const GOLD = '#c9a227';

    public const DEFAULT = '#1a7c4a';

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
