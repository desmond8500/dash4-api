<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Badge : un modèle affecté à une personne, lié au besoin à un client ou à un projet, avec son numéro,
 * sa validité et son état (à imprimer → imprimé → remis → rendu, expiré ou perdu).
 * Les colonnes de personne d'avant (prénom, nom…) sont passées dans `badge_holders`.
 */
class Badge extends Model
{
    use SoftDeletes;

    public const STATUSES = [
        'to_print' => 'À imprimer',
        'printed' => 'Imprimé',
        'given' => 'Remis',
        'returned' => 'Rendu',
        'expired' => 'Expiré',
        'lost' => 'Perdu',
    ];

    /** États où le badge est en circulation : une personne n'a qu'un badge actif par modèle. */
    public const ACTIVE = ['to_print', 'printed', 'given'];

    protected $fillable = ['badge_holder_id', 'badge_template_id', 'project_id', 'client_id', 'number', 'valid_until'];

    protected $attributes = ['status' => 'to_print'];

    protected function casts(): array
    {
        return ['valid_until' => 'date', 'printed_at' => 'datetime', 'given_at' => 'datetime', 'returned_at' => 'datetime', 'expiry_notified_at' => 'datetime'];
    }

    public function holder(): BelongsTo
    {
        return $this->belongsTo(BadgeHolder::class, 'badge_holder_id')->withTrashed();
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class)->withTrashed();
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class)->withTrashed();
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(BadgeTemplate::class, 'badge_template_id')->withTrashed();
    }

    public function events(): HasMany
    {
        return $this->hasMany(BadgeEvent::class)->latest()->orderByDesc('id');
    }

    /** Badges encore en circulation (imprimés ou remis) dont la personne est partie : à récupérer. */
    public function scopeToCollect(\Illuminate\Database\Eloquent\Builder $q): \Illuminate\Database\Eloquent\Builder
    {
        return $q->whereIn('status', ['printed', 'given'])->whereHas('holder', fn ($h) => $h->where('status', 'left'));
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE, true);
    }

    public function fullName(): string
    {
        return $this->holder?->fullName() ?? '';
    }

    /** Change l'état, date l'étape et l'inscrit à l'historique. */
    public function moveTo(string $status, ?int $userId, ?string $note = null): void
    {
        if ($this->status === $status && $note === null) {
            return;
        }
        $this->status = $status;
        match ($status) {
            'printed' => $this->printed_at = now(),
            'given' => $this->given_at = now(),
            'returned' => $this->returned_at = now(),
            default => null,
        };
        $this->save();
        $this->events()->create(['status' => $status, 'note' => $note, 'created_by' => $userId]);
    }
}
