<?php

namespace App\Http\Middleware;

use App\Models\BrandHubToken;
use App\Support\BrandHub\BrandHubException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Jeton d'envoi du Brand Hub (en-tête Authorization: Bearer …), distinct des comptes Dash4. */
class AuthenticateBrandHubToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $plain = $request->bearerToken();
        $token = $plain ? self::resolve($plain) : null;
        if (! $token && ! $plain && self::openFor($request)) {
            $token = BrandHubToken::openAccess();
        }
        if (! $token) {
            throw new BrandHubException(401, 'UNAUTHENTICATED', 'Jeton d\'envoi absent, invalide ou révoqué.');
        }
        if (! $token->last_used_at || $token->last_used_at->diffInMinutes(now()) >= 1) {
            $token->forceFill(['last_used_at' => now()])->saveQuietly();
        }
        $request->attributes->set('brand_hub_token', $token);

        return $next($request);
    }

    /** Jeton d'envoi ou clé partagée. */
    public static function resolve(string $plain): ?BrandHubToken
    {
        return BrandHubToken::findActive($plain) ?? self::sharedKey($plain);
    }

    /** Clé partagée du .env (BRAND_HUB_SHARED_KEY), comparée en temps constant ; trop courte, elle est ignorée. */
    private static function sharedKey(string $plain): ?BrandHubToken
    {
        $key = (string) config('brandhub.shared_key');

        return strlen($key) >= 24 && hash_equals($key, $plain) ? BrandHubToken::sharedKey() : null;
    }

    /** Mode développement (BRAND_HUB_ACCESS) : lectures, ou tout, sans jeton. */
    public static function openFor(Request $request): bool
    {
        return match (config('brandhub.access')) {
            'open' => true,
            'read' => $request->isMethodSafe(),
            default => false,
        };
    }
}
