<?php

namespace App\Support;

/**
 * Éléments qu'on range dans une baie : libellé, hauteur par défaut (U) et couleur du schéma.
 * Même liste que RACK_ITEM_TYPES de @dash4/shared.
 */
class RackTypes
{
    public const TYPES = [
        'patch_panel' => ['Panneau de brassage', 1, '#1f2937'],
        'cable_manager' => ['Passe-câbles', 1, '#9ca3af'],
        'switch' => ['Switch', 1, '#2563eb'],
        'router' => ['Routeur', 1, '#0891b2'],
        'firewall' => ['Pare-feu', 1, '#dc2626'],
        'load_balancer' => ['Répartiteur de charge', 1, '#db2777'],
        'server' => ['Serveur', 2, '#475569'],
        'nvr' => ['Enregistreur (NVR / DVR)', 2, '#7c3aed'],
        'nas' => ['NAS', 2, '#16a34a'],
        'storage' => ['Baie de stockage', 2, '#d97706'],
        'tape' => ['Lecteur de bandes', 2, '#78716c'],
        'kvm' => ['Console KVM', 1, '#4b5563'],
        'monitor' => ['Écran', 6, '#1e40af'],
        'shelf' => ['Tablette', 1, '#a8a29e'],
        'ups' => ['Onduleur', 2, '#0f766e'],
        'pdu' => ['Bandeau de prises (PDU)', 1, '#ea580c'],
        'blank' => ['Obturateur', 1, '#d1d5db'],
        'other' => ['Autre', 1, '#64748b'],
    ];

    public static function label(string $type): string
    {
        return self::TYPES[$type][0] ?? $type;
    }

    public static function color(string $type): string
    {
        return self::TYPES[$type][2] ?? '#64748b';
    }

    /** Texte lisible (blanc ou noir) sur une couleur de fond. */
    public static function textOn(string $hex): string
    {
        [$r, $g, $b] = sscanf(ltrim($hex, '#'), '%02x%02x%02x');

        return (0.299 * $r + 0.587 * $g + 0.114 * $b) > 150 ? '#111827' : '#ffffff';
    }
}
