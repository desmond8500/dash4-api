<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Modèle de badge, lié au besoin à un client ou à un projet : carte CR80 (85,6 × 54 mm) en paysage ou
 * en portrait, recto et verso facultatif, éléments placés librement (`front_layout`, `back_layout`,
 * voir BadgeLayout), logo et fonds, numérotation propre (`number_format`, `next_number`).
 * Sans mise en page enregistrée, le recto reprend les réglages d'avant (couleurs, titre, champs cochés).
 */
#[Fillable(['client_id', 'project_id', 'name', 'description', 'orientation', 'has_back', 'primary_color', 'text_color', 'title', 'subtitle', 'fields', 'footer', 'front_layout', 'back_layout', 'number_format', 'default_validity_months'])]
class BadgeTemplate extends Model
{
    use SoftDeletes;

    public const FIELDS = [
        'job_title' => 'Fonction',
        'department' => 'Service',
        'division' => 'Direction',
        'employee_number' => 'Matricule',
        'valid_until' => "Valable jusqu'au",
    ];

    protected $attributes = ['orientation' => 'landscape', 'primary_color' => '#1d4ed8', 'text_color' => '#111827', 'has_back' => false, 'number_format' => '{####}', 'next_number' => 1];

    protected function casts(): array
    {
        return ['fields' => 'array', 'front_layout' => 'array', 'back_layout' => 'array', 'has_back' => 'boolean', 'next_number' => 'integer', 'default_validity_months' => 'integer'];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class)->withTrashed();
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class)->withTrashed();
    }

    public function badges(): HasMany
    {
        return $this->hasMany(Badge::class);
    }

    public function activeBadges(): HasMany
    {
        return $this->badges()->whereIn('status', Badge::ACTIVE);
    }

    public function toPrintBadges(): HasMany
    {
        return $this->badges()->where('status', 'to_print');
    }

    /** Prend le numéro suivant du compteur du modèle (à appeler dans une transaction). */
    public function takeNumber(): string
    {
        $fresh = static::query()->whereKey($this->id)->lockForUpdate()->firstOrFail();
        $n = $fresh->next_number;
        $fresh->forceFill(['next_number' => $n + 1])->saveQuietly();
        $this->next_number = $n + 1;

        return \App\Support\BadgeLayout::formatNumber($this->number_format ?: '{####}', $n);
    }

    /** @return list<string> */
    public function printedFields(): array
    {
        return array_values(array_intersect($this->fields ?? ['job_title', 'department'], array_keys(self::FIELDS)));
    }
}
