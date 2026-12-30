<?php

namespace App\Models;

use App\Enums\ProjectStatus;
use App\Models\Concerns\HasAttachments;
use App\Models\Concerns\HasLinkedContacts;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

#[Fillable([
    'client_uuid', 'client_id', 'parent_id', 'client_branding', 'name', 'description', 'status', 'manager_id',
    'start_date', 'end_date', 'address', 'latitude', 'longitude', 'is_favorite',
])]
class Project extends Model
{
    use HasAttachments, HasFactory, HasLinkedContacts, LogsActivity, SoftDeletes;

    protected $attributes = [
        'status' => 'in_progress',
        'is_favorite' => false,
        'client_branding' => false,
    ];

    protected function casts(): array
    {
        return [
            'status' => ProjectStatus::class,
            'start_date' => 'date',
            'end_date' => 'date',
            'latitude' => 'float',
            'longitude' => 'float',
            'is_favorite' => 'boolean',
            'client_branding' => 'boolean',
            'client_visible' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        // Espace client : un projet passé à un autre client n'est plus montré tant qu'on ne le décide pas
        static::updating(function (Project $p): void {
            if ($p->isDirty('client_id')) {
                $p->client_visible = false;
            }
        });
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class)->withTrashed();
    }

    /** Projet parent d'un sous-projet (un seul niveau). */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id')->withTrashed();
    }

    /** Sous-projets. */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('name');
    }

    /**
     * Client dont les informations remplacent celles de l'entreprise sur les documents : le client du
     * projet parent, pour un sous-projet réglé ainsi. Null : documents au nom de l'entreprise.
     */
    public function documentsClient(): ?Client
    {
        if (! $this->parent_id || ! $this->client_branding) {
            return null;
        }

        return $this->parent?->client;
    }

    /** Techniciens affectés : ils voient la partie chantier du projet, rien d'autre. */
    public function technicians(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'project_technicians')->withTimestamps()->orderBy('lastname')->orderBy('firstname');
    }

    public function manager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** « Ses projets » : ceux dont on est chef de projet ou qu'on a créés. */
    public function buildings(): HasMany
    {
        return $this->hasMany(Building::class)->orderBy('position')->orderBy('id');
    }

    /** Baies (racks) du chantier. */
    public function racks(): HasMany
    {
        return $this->hasMany(Rack::class)->orderBy('position')->orderBy('id');
    }

    public function installedSystems(): HasMany
    {
        return $this->hasMany(InstalledSystem::class)->orderBy('position')->orderBy('id');
    }

    public function plans(): HasMany
    {
        return $this->hasMany(Plan::class)->orderBy('position')->orderBy('id');
    }

    public function quantities(): HasMany
    {
        return $this->hasMany(Quantity::class)->latest()->orderByDesc('id');
    }

    public function sheets(): HasMany
    {
        return $this->hasMany(Sheet::class)->latest()->orderByDesc('id');
    }

    public function badges(): HasMany
    {
        return $this->hasMany(Badge::class)->orderBy('id');
    }

    public function receptionReports(): HasMany
    {
        return $this->hasMany(ReceptionReport::class)->latest('date')->orderByDesc('id');
    }

    public function isOwnedBy(User $user): bool
    {
        return $this->manager_id === $user->id || $this->created_by === $user->id;
    }

    /**
     * `projects.view` : tous ; `projects.view.own` : ses projets.
     * Technicien : les projets de ses tâches, quand les tâches existeront (rien pour l'instant).
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->can('projects.view')) {
            return $query;
        }

        if ($user->can('projects.view.own') && ! $user->isTechnician()) {
            return $query->where(fn ($q) => $q->where('manager_id', $user->id)->orWhere('created_by', $user->id));
        }

        return $query->whereRaw('1 = 0');
    }

    /**
     * Projets dont l'utilisateur voit le chantier (bâtiments, plans, systèmes, équipements, PV, DOE) :
     * `sites.view` : tous ; technicien (`sites.view.own`) : ceux où il est affecté ou a une tâche ;
     * autre compte avec `sites.view.own` : ses projets.
     */
    public function scopeSiteVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->can('sites.view')) {
            return $query;
        }
        if (! $user->can('sites.view.own')) {
            return $query->whereRaw('1 = 0');
        }
        if ($user->isTechnician()) {
            return $query->where(fn ($q) => $q
                ->whereIn('id', fn ($s) => $s->select('project_id')->from('project_technicians')->where('user_id', $user->id))
                ->orWhereIn('id', Task::query()->whereNotNull('project_id')->whereHas('assignees', fn ($a) => $a->whereKey($user->id))->select('project_id')));
        }

        return $query->where(fn ($q) => $q->where('manager_id', $user->id)->orWhere('created_by', $user->id));
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['client_id', 'parent_id', 'client_branding', 'name', 'description', 'status', 'manager_id', 'start_date', 'end_date', 'address', 'is_favorite'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName('projects');
    }
}
