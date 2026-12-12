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
        $token = $plain ? BrandHubToken::findActive($plain) : null;
        if (! $token) {
            throw new BrandHubException(401, 'UNAUTHENTICATED', 'Jeton d\'envoi absent, invalide ou révoqué.');
        }
        if (! $token->last_used_at || $token->last_used_at->diffInMinutes(now()) >= 1) {
            $token->forceFill(['last_used_at' => now()])->saveQuietly();
        }
        $request->attributes->set('brand_hub_token', $token);

        return $next($request);
    }
}
