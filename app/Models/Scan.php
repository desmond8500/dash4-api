<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;

/**
 * Document scanné reçu de l'imprimante (e-mail, dossier FTP) ou envoyé depuis le poste, en attente
 * d'être rattaché à une fiche (projet, rapport, devis…). Rattaché, son fichier devient un document de la fiche.
 */
class Scan extends Model
{
    use SoftDeletes;

    public const SOURCES = ['email' => 'E-mail de l\'imprimante', 'folder' => 'Dossier de l\'imprimante', 'upload' => 'Envoyé depuis le poste'];

    public const STATUSES = ['new' => 'À classer', 'attached' => 'Rattaché', 'ignored' => 'Ignoré'];

    /** Formats acceptés : PDF et images (les multifonctions scannent en PDF, JPEG ou TIFF). */
    public const EXTENSIONS = ['pdf', 'jpg', 'jpeg', 'png', 'tif', 'tiff', 'webp', 'heic'];

    public const MAX_BYTES = 20 * 1024 * 1024;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['received_at' => 'datetime', 'handled_at' => 'datetime', 'size' => 'integer'];
    }

    protected static function booted(): void
    {
        // Le fichier d'un scan supprimé avant d'être classé est effacé ; rattaché, il appartient au document
        static::deleted(function (Scan $scan) {
            if ($scan->status !== 'attached') {
                Storage::disk(Document::DISK)->delete($scan->path);
            }
        });
    }

    public function printer(): BelongsTo
    {
        return $this->belongsTo(Printer::class)->withTrashed();
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class)->withTrashed();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function handler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by');
    }

    public static function allowedName(string $name): bool
    {
        return in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::EXTENSIONS, true);
    }
}
