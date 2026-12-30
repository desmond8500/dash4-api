<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;

/**
 * Compte d'un client pour l'espace client. Séparé de `User` : son jeton n'est accepté que sur /api/v1/portal/*
 * (AppServiceProvider), et les routes de l'ERP refusent tout compte qui n'est pas un `User` (EnsureUserIsActive).
 */
#[Fillable(['client_id', 'contact_id', 'name', 'email', 'is_active'])]
#[Hidden(['password', 'setup_token'])]
class ClientAccount extends Authenticatable
{
    use HasApiTokens, Notifiable;

    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'is_active' => 'boolean',
            'setup_expires_at' => 'datetime',
            'invited_at' => 'datetime',
            'last_login_at' => 'datetime',
        ];
    }

    /** Null si le client est à la corbeille : le compte ne marche plus. */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function isUsable(): bool
    {
        return $this->is_active && $this->client !== null;
    }

    /** Nouveau lien pour choisir un mot de passe ; le précédent ne marche plus. Seule son empreinte est gardée. */
    public function issueSetupLink(\DateTimeInterface $expiresAt): string
    {
        $token = Str::random(64);
        $this->forceFill(['setup_token' => hash('sha256', $token), 'setup_expires_at' => $expiresAt])->save();

        return config('dash4.web_url').'/client/mot-de-passe?token='.$token;
    }

    public static function findBySetupToken(string $token): ?self
    {
        return self::query()->where('setup_token', hash('sha256', $token))->where('setup_expires_at', '>', now())->first();
    }
}
