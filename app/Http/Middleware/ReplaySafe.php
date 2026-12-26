<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Création envoyée par la file d'attente du téléphone (`client_uuid`) : une réponse perdue en route fait répéter
 * l'envoi. Pour les fiches qui ne gardent pas `client_uuid` en base (bâtiment, système, quantitatif…), la création
 * déjà faite est reconnue ici et n'est pas refaite. Sans `client_uuid` (site web), rien ne change.
 */
class ReplaySafe
{
    /** Une action reste au plus quelques semaines dans un téléphone sans réseau. */
    private const DONE_DAYS = 60;

    /** Au-delà, un envoi interrompu en plein traitement peut être refait. */
    private const RUNNING_SECONDS = 180;

    public function handle(Request $request, Closure $next): Response
    {
        $uuid = $request->input('client_uuid');
        if (! is_string($uuid) || ! Str::isUuid($uuid)) {
            return $next($request);
        }

        $key = 'replay:'.sha1(($request->user()?->getKey() ?? '').'|'.$request->path().'|'.strtolower($uuid));
        if (! Cache::add($key, 'running', self::RUNNING_SECONDS)) {
            return Cache::get($key) === 'done'
                ? response()->json(['data' => null, 'message' => 'Déjà enregistré.'])
                // Premier envoi encore en cours : le téléphone réessaie plus tard, rien n'est perdu
                : response()->json(['message' => 'Enregistrement en cours, réessayez dans un instant.'], 503);
        }

        $response = $next($request);
        $response->isSuccessful()
            ? Cache::put($key, 'done', now()->addDays(self::DONE_DAYS))
            : Cache::forget($key);

        return $response;
    }
}
