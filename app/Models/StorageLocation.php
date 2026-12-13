<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use App\Support\StorageLocationTree;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Emplacement du magasin : étagère, rayon, armoire, véhicule… rangé éventuellement dans un autre (parent). */
#[Fillable(['parent_id', 'name', 'code', 'description', 'is_active'])]
class StorageLocation extends Model
{
    use SoftDeletes;

    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'parent_id' => 'integer'];
    }

    protected static function booted(): void
    {
        // L'arbre gardé en mémoire est recalculé après chaque changement
        static::saved(fn () => StorageLocationTree::forget());
        static::deleted(fn () => StorageLocationTree::forget());
        static::restored(fn () => StorageLocationTree::forget());
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /** « Magasin › Armoire A › Étagère 2 ». */
    public function path(): string
    {
        return StorageLocationTree::path($this->id) ?? $this->name;
    }

    public function articles(): HasMany
    {
        return $this->hasMany(Article::class);
    }
}
