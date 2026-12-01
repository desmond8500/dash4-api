<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Activité d'un stagiaire notée par son tuteur (mission, formation, travail réalisé), pour le rapport de stage. */
class InternActivity extends Model
{
    protected $fillable = ['date', 'title', 'description', 'project_id'];

    protected function casts(): array
    {
        return ['date' => 'date'];
    }

    public function intern(): BelongsTo
    {
        return $this->belongsTo(Intern::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class)->withTrashed();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
