<?php

namespace App\Support;

/**
 * Fiche d'évaluation du stage, modèle de l'École supérieure polytechnique (UCAD) : questions générales,
 * appréciations, note sur 20 et grille d'évaluation (trois parties de cinq critères, quatre niveaux chacun).
 */
class InternEvaluation
{
    public const GRID = [
        ['key' => 'presentation', 'label' => "Présentation de l'étudiant", 'criteria' => [
            ['key' => 'superiors', 'label' => 'Rapports avec supérieurs', 'options' => ['insolent, conflictuel', 'réservé', 'correct', 'respectueux']],
            ['key' => 'staff', 'label' => 'Rapport avec personnel', 'options' => ['insolent, renfermé', 'réservé', 'sociable', 'chaleureux']],
            ['key' => 'availability', 'label' => 'Disponibilité', 'options' => ['indisponible', 'disponible', 'très disponible', "reste après l'heure"]],
            ['key' => 'punctuality', 'label' => 'Retards & absences', 'options' => ['injustifiés fréquents', 'rares', "toujours à l'heure", 'arrive en avance']],
            ['key' => 'overall', 'label' => 'Impression générale', 'options' => ['médiocre', 'moyenne', 'bonne', 'excellente']],
        ]],
        ['key' => 'personality', 'label' => "Personnalité de l'étudiant", 'criteria' => [
            ['key' => 'character', 'label' => 'Caractère', 'options' => ['superficiel, velléitaire', 'attentif, ouvert', 'curieux, déterminé', 'créatif, entreprenant']],
            ['key' => 'behaviour', 'label' => 'Comportement', 'options' => ["réticent, ne s'intègre pas", 'effacé, reste en marge', 'sociable, coopératif', 'moteur, rayonnant']],
            ['key' => 'perseverance', 'label' => 'Persévérance au travail', 'options' => ['irrégulier, négligent', 'consciencieux, persévérant', 'actif, réfléchi', 'dynamique, méthodique']],
            ['key' => 'speed', 'label' => 'Rapidité (dans le travail)', 'options' => ['trop lent', 'lent', 'rapide', 'très rapide']],
            ['key' => 'overall', 'label' => 'Impression générale', 'options' => ['médiocre', 'moyenne', 'bonne', 'excellente']],
        ]],
        ['key' => 'work', 'label' => "Travail de l'étudiant", 'criteria' => [
            ['key' => 'level', 'label' => 'Niveau dans le travail', 'options' => ['ouvrier', 'technicien, débutant', 'technicien supérieur', 'ingénieur']],
            ['key' => 'autonomy', 'label' => 'Autonomie', 'options' => ['toujours assisté', 'peu assisté', 'autonome', 'totalement autonome']],
            ['key' => 'understanding', 'label' => 'Compréhension du travail', 'options' => ['totalement incompris', 'en partie compris', 'compris', 'parfaitement compris']],
            ['key' => 'results', 'label' => 'Résultats', 'options' => ['aucun, erronés', 'trop scolaires', 'concrets', 'techniques, industriels']],
            ['key' => 'overall', 'label' => 'Impression générale', 'options' => ['médiocre', 'moyenne', 'bonne', 'excellente']],
        ]],
    ];

    /** Clés de la grille : « presentation-superiors », … */
    public static function keys(): array
    {
        $keys = [];
        foreach (self::GRID as $section) {
            foreach ($section['criteria'] as $c) {
                $keys[] = $section['key'].'-'.$c['key'];
            }
        }

        return $keys;
    }

    /** Évaluation enregistrée, nettoyée : grille réduite aux clés connues (choix de 0 à 3). */
    public static function normalize(?array $data): ?array
    {
        if ($data === null) {
            return null;
        }
        $grid = [];
        foreach (self::keys() as $key) {
            $v = $data['grid'][$key] ?? null;
            if (is_int($v) && $v >= 0 && $v <= 3) {
                $grid[$key] = $v;
            }
        }

        return [
            'has_report' => isset($data['has_report']) ? (bool) $data['has_report'] : null,
            'general' => $data['general'] ?? null,
            'strengths' => $data['strengths'] ?? null,
            'weaknesses' => $data['weaknesses'] ?? null,
            'problems' => $data['problems'] ?? null,
            'grade' => isset($data['grade']) ? (float) $data['grade'] : null,
            'date' => $data['date'] ?? null,
            'grid' => (object) $grid,
        ];
    }
}
