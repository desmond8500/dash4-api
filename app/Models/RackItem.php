<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Élément d'une baie : type, nom, position (U du bas) et hauteur en U, face avant ou arrière, équipement lié. */
#[Fillable(['client_uuid', 'equipment_id', 'type', 'label', 'position_u', 'height_u', 'face', 'color', 'notes'])]
class RackItem extends Model
{
    protected $touches = ['rack'];

    protected function casts(): array
    {
        return ['position_u' => 'integer', 'height_u' => 'integer', 'equipment_id' => 'integer'];
    }

    public function rack(): BelongsTo
    {
        return $this->belongsTo(Rack::class)->withTrashed();
    }

    public function equipment(): BelongsTo
    {
        return $this->belongsTo(Equipment::class);
    }

    /** Dernière unité occupée (en haut). */
    public function topU(): int
    {
        return $this->position_u + $this->height_u - 1;
    }
}
