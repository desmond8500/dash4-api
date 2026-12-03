<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Visite de chantier : carte des besoins (nœuds `{id, parent_id, label, notes, article_id, quantity, unit,
 * color, position}`, `parent_id` nul = branche principale), client ou prospect, devis généré.
 */
class SiteSurvey extends Model
{
    use SoftDeletes;

    protected $fillable = ['uuid', 'title', 'client_id', 'project_id', 'prospect', 'address', 'visited_at', 'notes', 'nodes'];

    protected $attributes = ['revision' => 0];

    protected function casts(): array
    {
        return ['prospect' => 'array', 'nodes' => 'array', 'visited_at' => 'date', 'revision' => 'integer'];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function quote(): BelongsTo
    {
        return $this->belongsTo(Quote::class)->withTrashed();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Visites que le compte peut voir : toutes avec `site_surveys.view`, sinon les siennes. */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $user->can('site_surveys.view') ? $query : $query->where('created_by', $user->id);
    }

    public function isVisibleTo(User $user): bool
    {
        return $user->can('site_surveys.view') || ($user->can('site_surveys.view.own') && $this->created_by === $user->id);
    }
}
