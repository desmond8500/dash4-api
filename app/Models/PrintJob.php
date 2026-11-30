<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Impression envoyée à une imprimante par e-mail : trace de qui a imprimé quoi, réussie ou non. */
class PrintJob extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['copies' => 'integer', 'size' => 'integer'];
    }

    public function printer(): BelongsTo
    {
        return $this->belongsTo(Printer::class)->withTrashed();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
