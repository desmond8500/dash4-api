<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Refuse toute requête d'un compte désactivé, même avec un jeton encore valide. */
class EnsureUserIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        // Espace client : un compte client n'entre jamais dans l'ERP
        abort_if($user && ! $user instanceof User, 401, 'Compte non autorisé.');

        if ($user && ! $user->is_active) {
            $user->tokens()->delete();

            return response()->json(['message' => 'Ce compte est désactivé.'], 403);
        }

        return $next($request);
    }
}
