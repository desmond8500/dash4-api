<?php

namespace App\Support;

use App\Models\Badge;
use App\Models\BadgeHolder;
use App\Models\BadgeTemplate;

/**
 * Mise en page libre d'un badge (carte CR80 85,6 × 54 mm, paysage ou portrait) : une liste d'éléments placés
 * en millimètres — texte fixe, champ de la personne ou du badge, photo, logo, forme colorée — dessinés
 * dans l'ordre (le dernier par-dessus). Mêmes règles que `badgeFieldValue` de @dash4/shared, qui fait l'aperçu.
 */
final class BadgeLayout
{
    public const CARD_LONG = 85.6;

    public const CARD_SHORT = 54.0;

    public const TYPES = ['text', 'field', 'photo', 'logo', 'shape'];

    /** Champs que l'on peut imprimer, et leur libellé par défaut. */
    public const FIELDS = [
        'full_name' => 'Prénom et nom',
        'firstname' => 'Prénom',
        'lastname' => 'Nom',
        'job_title' => 'Fonction',
        'department' => 'Service',
        'division' => 'Direction',
        'company' => 'Société',
        'employee_number' => 'Matricule',
        'number' => 'N° de badge',
        'valid_until' => "Valable jusqu'au",
        'phone' => 'Téléphone',
        'email' => 'E-mail',
        'blood_group' => 'Groupe sanguin',
        'emergency_contact' => "Contact d'urgence",
        'extra_1' => 'Autre 1',
        'extra_2' => 'Autre 2',
        'project' => 'Projet',
        'client' => 'Client',
    ];

    public const MAX_ELEMENTS = 60;

    /** @return array{0: float, 1: float} largeur et hauteur de la carte en mm */
    public static function size(string $orientation): array
    {
        return $orientation === 'portrait' ? [self::CARD_SHORT, self::CARD_LONG] : [self::CARD_LONG, self::CARD_SHORT];
    }

    /** Règles de validation d'une face (`front_layout` ou `back_layout`). */
    public static function rules(string $key): array
    {
        $hex = 'regex:/^#[0-9a-fA-F]{6}$/';

        return [
            $key => ['sometimes', 'nullable', 'array', 'max:'.self::MAX_ELEMENTS],
            "{$key}.*.id" => ['required', 'string', 'max:40'],
            "{$key}.*.type" => ['required', 'string', 'in:'.implode(',', self::TYPES)],
            "{$key}.*.x" => ['required', 'numeric', 'min:-20', 'max:110'],
            "{$key}.*.y" => ['required', 'numeric', 'min:-20', 'max:110'],
            "{$key}.*.w" => ['required', 'numeric', 'min:1', 'max:110'],
            "{$key}.*.h" => ['required', 'numeric', 'min:1', 'max:110'],
            "{$key}.*.text" => ['nullable', 'string', 'max:300'],
            "{$key}.*.field" => ['nullable', 'required_if:'.$key.'.*.type,field', 'string', 'in:'.implode(',', array_keys(self::FIELDS))],
            "{$key}.*.label" => ['nullable', 'string', 'max:60'],
            "{$key}.*.font_size" => ['nullable', 'numeric', 'min:3', 'max:40'],
            "{$key}.*.bold" => ['nullable', 'boolean'],
            "{$key}.*.italic" => ['nullable', 'boolean'],
            "{$key}.*.uppercase" => ['nullable', 'boolean'],
            "{$key}.*.align" => ['nullable', 'in:left,center,right'],
            "{$key}.*.color" => ['nullable', 'string', $hex],
            "{$key}.*.background" => ['nullable', 'string', $hex],
            "{$key}.*.border_color" => ['nullable', 'string', $hex],
            "{$key}.*.radius" => ['nullable', 'numeric', 'min:0', 'max:30'],
        ];
    }

    /**
     * Garde les seules clés connues, arrondies au dixième de mm, pour stocker une face propre.
     *
     * @param  list<array<string, mixed>>|null  $elements
     * @return list<array<string, mixed>>|null
     */
    public static function clean(?array $elements): ?array
    {
        if ($elements === null) {
            return null;
        }

        return array_values(array_map(function (array $e) {
            $out = ['id' => (string) $e['id'], 'type' => $e['type']];
            foreach (['x', 'y', 'w', 'h'] as $k) {
                $out[$k] = round((float) $e[$k], 1);
            }
            foreach (['text', 'field', 'label', 'align', 'color', 'background', 'border_color'] as $k) {
                if (isset($e[$k]) && $e[$k] !== '') {
                    $out[$k] = (string) $e[$k];
                }
            }
            foreach (['font_size', 'radius'] as $k) {
                if (isset($e[$k])) {
                    $out[$k] = round((float) $e[$k], 1);
                }
            }
            foreach (['bold', 'italic', 'uppercase'] as $k) {
                if (! empty($e[$k])) {
                    $out[$k] = true;
                }
            }

            return $out;
        }, $elements));
    }

    /**
     * Recto d'un modèle sans mise en page enregistrée : reprend les réglages d'avant (bandeau de couleur,
     * titre, sous-titre, logo, photo, nom, champs cochés, pied), pour que les anciens modèles s'impriment pareil.
     *
     * @return list<array<string, mixed>>
     */
    public static function defaultFront(BadgeTemplate $t): array
    {
        $portrait = $t->orientation === 'portrait';
        [$w, $h] = self::size($t->orientation ?? 'landscape');
        $primary = $t->primary_color ?: '#1d4ed8';
        $ink = $t->text_color ?: '#111827';
        $fields = $t->printedFields();
        $els = [
            ['id' => 'band', 'type' => 'shape', 'x' => 0, 'y' => 0, 'w' => $w, 'h' => 11, 'background' => $primary],
            ['id' => 'title', 'type' => 'text', 'x' => 3, 'y' => 1.5, 'w' => $w - 26, 'h' => 4.5, 'text' => $t->title ?: 'Badge', 'font_size' => 8, 'bold' => true, 'color' => '#ffffff'],
        ];
        if ($t->subtitle) {
            $els[] = ['id' => 'subtitle', 'type' => 'text', 'x' => 3, 'y' => 6, 'w' => $w - 26, 'h' => 4, 'text' => $t->subtitle, 'font_size' => 6, 'color' => '#ffffff'];
        }
        $els[] = ['id' => 'logo', 'type' => 'logo', 'x' => $w - 22, 'y' => 1.5, 'w' => 20, 'h' => 8];

        if ($portrait) {
            $els[] = ['id' => 'photo', 'type' => 'photo', 'x' => 16, 'y' => 14, 'w' => 22, 'h' => 28, 'border_color' => '#d1d5db'];
            $els[] = ['id' => 'name', 'type' => 'field', 'field' => 'full_name', 'x' => 3, 'y' => 45, 'w' => $w - 6, 'h' => 5, 'font_size' => 10, 'bold' => true, 'align' => 'center', 'color' => $ink];
            $y = 51;
            foreach ($fields as $f) {
                $els[] = ['id' => "f-{$f}", 'type' => 'field', 'field' => $f, 'label' => BadgeTemplate::FIELDS[$f] ?? null, 'x' => 3, 'y' => $y, 'w' => $w - 6, 'h' => 6, 'font_size' => 7, 'align' => 'center', 'color' => $ink];
                $y += 6.5;
            }
        } else {
            $els[] = ['id' => 'photo', 'type' => 'photo', 'x' => 3, 'y' => 14, 'w' => 22, 'h' => 28, 'border_color' => '#d1d5db'];
            $els[] = ['id' => 'name', 'type' => 'field', 'field' => 'full_name', 'x' => 28, 'y' => 14, 'w' => $w - 31, 'h' => 5, 'font_size' => 10, 'bold' => true, 'color' => $ink];
            $y = 20;
            foreach ($fields as $f) {
                $els[] = ['id' => "f-{$f}", 'type' => 'field', 'field' => $f, 'label' => BadgeTemplate::FIELDS[$f] ?? null, 'x' => 28, 'y' => $y, 'w' => $w - 31, 'h' => 6, 'font_size' => 7, 'color' => $ink];
                $y += 6.5;
            }
        }
        if ($t->footer) {
            $els[] = ['id' => 'footer-band', 'type' => 'shape', 'x' => 0, 'y' => $h - 5, 'w' => $w, 'h' => 5, 'background' => $primary];
            $els[] = ['id' => 'footer', 'type' => 'text', 'x' => 2, 'y' => $h - 4, 'w' => $w - 4, 'h' => 3.5, 'text' => $t->footer, 'font_size' => 5.5, 'align' => 'center', 'color' => '#ffffff'];
        }

        return $els;
    }

    /** @return list<array<string, mixed>> */
    public static function front(BadgeTemplate $t): array
    {
        return $t->front_layout ?? self::defaultFront($t);
    }

    /** @return list<array<string, mixed>> */
    public static function back(BadgeTemplate $t): array
    {
        return $t->has_back ? ($t->back_layout ?? []) : [];
    }

    /** Texte d'un champ pour ce badge (vide si la personne ne l'a pas renseigné). */
    public static function value(string $field, ?Badge $badge, ?BadgeHolder $holder): string
    {
        $v = match ($field) {
            'full_name' => trim(($holder?->firstname ?? '').' '.mb_strtoupper((string) ($holder?->lastname ?? ''))),
            'lastname' => mb_strtoupper((string) ($holder?->lastname ?? '')),
            'company' => $holder?->client?->name ?? $holder?->company_name,
            'number' => $badge?->number,
            'valid_until' => $badge?->valid_until?->format('d/m/Y'),
            'project' => $badge?->project?->name,
            'client' => $badge?->client?->name,
            default => $holder?->{$field},
        };

        return trim((string) $v);
    }

    /**
     * Numéro de badge : `{####}` = compteur sur 4 chiffres, `{YYYY}` = année ; sans accolade, le compteur
     * est ajouté à la fin (« CBAO- » → « CBAO-12 »).
     */
    public static function formatNumber(string $format, int $counter, ?\DateTimeInterface $at = null): string
    {
        $year = ($at ?? now())->format('Y');
        $out = preg_replace_callback('/\{(#+)\}/', fn ($m) => str_pad((string) $counter, strlen($m[1]), '0', STR_PAD_LEFT), $format, -1, $count);
        $out = str_replace(['{YYYY}', '{YY}'], [$year, substr($year, 2)], (string) $out);

        return $count ? $out : $out.$counter;
    }
}
