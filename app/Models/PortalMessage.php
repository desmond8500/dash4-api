<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Échange avec le client sur un devis, visible dans son espace. À ne pas confondre avec les commentaires, internes. */
#[Fillable(['from_client', 'client_account_id', 'user_id', 'author_name', 'body'])]
class PortalMessage extends Model
{
    protected function casts(): array
    {
        return ['from_client' => 'boolean', 'read_at' => 'datetime'];
    }

    public function quote(): BelongsTo
    {
        return $this->belongsTo(Quote::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(ClientAccount::class, 'client_account_id');
    }

    /** @return array<string, mixed> */
    public function present(): array
    {
        return [
            'id' => $this->id,
            'from_client' => $this->from_client,
            'author' => $this->author_name,
            'body' => $this->body,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
