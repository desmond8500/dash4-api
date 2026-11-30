<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Porteur de badge : salarié d'un client ou d'un sous-traitant, visiteur… saisi une fois (à la main ou par
 * import), puis affecté à un ou plusieurs modèles de badge. Une personne partie garde son historique.
 */
class BadgeHolder extends Model
{
    use SoftDeletes;

    public const STATUSES = ['active' => 'Active', 'left' => 'Partie'];

    /** Champs saisis (formulaire, import). */
    public const EDITABLE = [
        'firstname', 'lastname', 'job_title', 'department', 'division', 'client_id', 'company_name', 'employee_number',
        'phone', 'email', 'blood_group', 'emergency_contact', 'extra_1', 'extra_2', 'status', 'left_at', 'notes',
    ];

    protected $fillable = self::EDITABLE;

    protected $attributes = ['status' => 'active'];

    protected function casts(): array
    {
        return ['left_at' => 'date'];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class)->withTrashed();
    }

    public function badges(): HasMany
    {
        return $this->hasMany(Badge::class);
    }

    public function activeBadges(): HasMany
    {
        return $this->badges()->whereIn('status', Badge::ACTIVE);
    }

    public function fullName(): string
    {
        return trim(($this->firstname ?? '').' '.$this->lastname);
    }

    public function scopeSearch(Builder $q, ?string $term): Builder
    {
        if (! $term) {
            return $q;
        }
        $like = '%'.$term.'%';

        return $q->where(fn ($w) => $w->where('lastname', 'like', $like)->orWhere('firstname', 'like', $like)
            ->orWhere('employee_number', 'like', $like)->orWhere('job_title', 'like', $like)->orWhere('company_name', 'like', $like)
            ->orWhereHas('client', fn ($c) => $c->where('name', 'like', $like)));
    }
}
