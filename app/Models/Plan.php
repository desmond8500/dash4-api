<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;

/** Plan d'un chantier (image ou PDF, fichier privé) avec les marqueurs des équipements. */
#[Fillable(['building_id', 'level_id', 'name', 'position', 'settings'])]
class Plan extends Model
{
    use SoftDeletes;

    public const DISK = 'local';

    /** Plan dessiné dans DashCAD (fichier .dashcad, JSON) ; les autres sont des PDF ou des images (anciens plans). */
    public const KIND_CAD = 'cad';

    public const CAD_MIME = 'application/vnd.dashcad+json';

    /** Projet DashCAD vide (format 2), comme un nouveau plan dans DashCAD. */
    public static function emptyCad(): string
    {
        return json_encode(['version' => 2, 'data' => [], 'unitName' => 'm', 'activeLayer' => -1, 'fieldsVisible' => true, 'sheet' => null, 'book' => ['pages' => [], 'logo' => ''], 'planGuard' => false]);
    }

    protected $touches = ['project'];

    protected function casts(): array
    {
        return ['settings' => 'array', 'renders' => 'array', 'revision' => 'integer'];
    }

    /** Réglages : calques masqués (identifiants de systèmes, `none` = sans système), légende affichée. */
    public function setting(string $key, mixed $default = null): mixed
    {
        return data_get($this->settings ?? [], $key, $default);
    }

    /** Aperçu d'une page (image avec repères et légende, faite par l'éditeur) : chemin sur le disque privé. */
    public function renderPath(int $page): ?string
    {
        $path = $this->renders[(string) $page]['path'] ?? null;

        return $path && Storage::disk(self::DISK)->exists($path) ? $path : null;
    }

    protected static function booted(): void
    {
        static::forceDeleted(function (Plan $p) {
            $paths = [$p->path, ...array_filter(array_column($p->renders ?? [], 'path'))];
            Storage::disk(self::DISK)->delete($paths);
            foreach ($paths as $path) {
                \App\Support\PdfImage::forget(self::DISK, $path);
            }
        });
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class)->withTrashed();
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class)->withTrashed();
    }

    public function level(): BelongsTo
    {
        return $this->belongsTo(Level::class);
    }

    public function markers(): HasMany
    {
        return $this->hasMany(PlanMarker::class)->orderBy('page')->orderBy('id');
    }
}
