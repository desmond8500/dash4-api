<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Baie (rack) d'un chantier : hauteur en U, emplacement (niveau, pièce), éléments rangés. */
#[Fillable(['level_id', 'room_id', 'name', 'height_u', 'depth_mm', 'description', 'position'])]
class Rack extends Model
{
    use SoftDeletes;

    protected $attributes = ['height_u' => 42];

    protected $touches = ['project'];

    protected function casts(): array
    {
        return ['height_u' => 'integer', 'depth_mm' => 'integer', 'position' => 'integer'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class)->withTrashed();
    }

    public function level(): BelongsTo
    {
        return $this->belongsTo(Level::class);
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(RackItem::class)->orderByDesc('position_u')->orderBy('id');
    }
}
