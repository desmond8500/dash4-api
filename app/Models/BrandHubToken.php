<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/** Jeton d'envoi de maquettes au Brand Hub : seul son empreinte SHA-256 est conservée. */
class BrandHubToken extends Model
{
    protected $fillable = ['name', 'token_hash', 'can_publish', 'last_used_at', 'revoked_at'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return ['can_publish' => 'boolean', 'last_used_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    /** Crée un jeton et renvoie [modèle, jeton en clair] ; le jeton en clair n'est affiché qu'une fois. */
    public static function issue(string $name, bool $canPublish = true): array
    {
        $plain = 'tyto_'.Str::random(48);
        $token = static::create(['name' => $name, 'token_hash' => hash('sha256', $plain), 'can_publish' => $canPublish]);

        return [$token, $plain];
    }

    /** Jeton interne de l'accès libre (développement) : jamais utilisable comme jeton, il n'a pas d'équivalent en clair. */
    public static function openAccess(): self
    {
        return static::firstOrCreate(
            ['token_hash' => str_repeat('0', 64)],
            ['name' => 'Accès libre (développement)', 'can_publish' => true],
        );
    }

    /** Jeton interne de la clé partagée du .env (les travaux de tous ses utilisateurs y sont rattachés). */
    public static function sharedKey(): self
    {
        return static::firstOrCreate(
            ['token_hash' => str_repeat('1', 64)],
            ['name' => 'Clé partagée', 'can_publish' => true],
        );
    }

    /** Jeton interne de l'adresse secrète du serveur MCP (BRAND_HUB_MCP_KEY). */
    public static function mcpKey(): self
    {
        return static::firstOrCreate(
            ['token_hash' => str_repeat('2', 64)],
            ['name' => 'Connecteur MCP', 'can_publish' => true],
        );
    }

    public static function findActive(string $plain): ?self
    {
        return static::query()->where('token_hash', hash('sha256', $plain))->whereNull('revoked_at')->first();
    }

    public function jobs(): HasMany
    {
        return $this->hasMany(BrandHubJob::class);
    }
}
