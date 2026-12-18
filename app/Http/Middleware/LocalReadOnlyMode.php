<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serveur local de secours, niveau 1 (DASH4_READ_ONLY=true) : pendant une coupure, on consulte seulement.
 * Toute modification est refusée (503), sauf la connexion et la déconnexion. Chaque réponse porte
 * l'en-tête `X-Dash4-Mode: local` pour que l'interface affiche le bandeau « Mode local ».
 */
class LocalReadOnlyMode
{
    public const MESSAGE = 'Mode local — consultation seule : les modifications seront possibles au retour du serveur principal.';

    private const ALLOWED_WRITES = ['api.v1.auth.login', 'api.v1.auth.logout'];

    public function handle(Request $request, Closure $next): Response
    {
        if (! config('dash4.read_only')) {
            return $next($request);
        }

        $response = ! $request->isMethodSafe() && ! in_array($request->route()?->getName(), self::ALLOWED_WRITES, true)
            ? response()->json(['message' => self::MESSAGE], 503)
            : $next($request);
        $response->headers->set('X-Dash4-Mode', 'local');

        return $response;
    }
}
