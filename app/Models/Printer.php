<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Imprimante (ou multifonction) du réseau de l'entreprise. Impression par e-mail (`print_email`),
 * scans reconnus par leur adresse d'expédition (`scan_sender`) ou leur sous-dossier (`scan_folder`).
 */
class Printer extends Model
{
    use SoftDeletes;

    /** Valeurs par défaut de la table, connues dès la création. */
    protected $attributes = ['is_default' => false, 'is_active' => true];

    protected $fillable = ['name', 'location', 'model', 'network_address', 'print_email', 'scan_sender', 'scan_folder', 'is_default', 'is_active', 'notes'];

    protected function casts(): array
    {
        return ['is_default' => 'boolean', 'is_active' => 'boolean'];
    }

    protected static function booted(): void
    {
        // Une seule imprimante par défaut
        static::saved(function (Printer $printer) {
            if ($printer->is_default && ($printer->wasRecentlyCreated || $printer->wasChanged('is_default'))) {
                static::query()->whereKeyNot($printer->id)->where('is_default', true)->update(['is_default' => false]);
            }
        });
    }

    public function canPrintByEmail(): bool
    {
        return $this->is_active && filled($this->print_email);
    }

    public function scans(): HasMany
    {
        return $this->hasMany(Scan::class);
    }

    public function jobs(): HasMany
    {
        return $this->hasMany(PrintJob::class);
    }
}
