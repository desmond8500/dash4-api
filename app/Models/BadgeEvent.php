<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Changement d'état d'un badge : à imprimer, imprimé, remis, rendu, expiré, perdu — avec la date et l'auteur. */
class BadgeEvent extends Model
{
    protected $fillable = ['status', 'note', 'created_by'];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
