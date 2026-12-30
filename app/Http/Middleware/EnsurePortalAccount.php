<?php

namespace App\Http\Middleware;

use App\Models\ClientAccount;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Espace client : un compte client actif, dont le client existe toujours. */
class EnsurePortalAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        $account = $request->user();
        abort_unless($account instanceof ClientAccount, 401, 'Connectez-vous à votre espace client.');

        if (! $account->isUsable()) {
            $account->tokens()->delete();

            return response()->json(['message' => 'Ce compte est désactivé.'], 403);
        }

        return $next($request);
    }
}
