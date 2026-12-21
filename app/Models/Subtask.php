<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['position', 'title'])]
class Subtask extends Model
{
    /** Une sous-tâche ajoutée, cochée ou supprimée remonte la tâche dans la synchro du mobile. */
    protected $touches = ['task'];

    protected $attributes = ['position' => 0, 'is_done' => false];

    protected function casts(): array
    {
        return ['is_done' => 'boolean', 'done_at' => 'datetime'];
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }
}
