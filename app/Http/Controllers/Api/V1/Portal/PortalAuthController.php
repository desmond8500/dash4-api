<?php

namespace App\Http\Controllers\Api\V1\Portal;

use App\Http\Controllers\Controller;
use App\Models\ClientAccount;
use App\Models\Company;
use App\Notifications\PortalLinkNotification;
use App\Support\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;

/** Espace client : connexion, choix du mot de passe (invitation ou oubli), déconnexion. */
class PortalAuthController extends Controller
{
    private const TOKEN_DAYS = 14;

    /** POST /api/v1/portal/auth/login — `email`, `password`. */
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ], [], ['email' => 'adresse e-mail', 'password' => 'mot de passe']);
        $account = ClientAccount::query()->where('email', $data['email'])->first();

        // Même réponse pour une adresse inconnue, un compte pas encore activé ou un mauvais mot de passe
        if (! $account?->password || ! Hash::check($data['password'], $account->password)) {
            throw ValidationException::withMessages(['email' => ['Adresse e-mail ou mot de passe incorrect.']]);
        }
        if (! $account->isUsable()) {
            return response()->json(['message' => 'Ce compte est désactivé.'], 403);
        }

        return $this->session($account);
    }

    /** POST /api/v1/portal/auth/forgot-password — réponse identique que le compte existe ou non. */
    public function forgot(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email']], [], ['email' => 'adresse e-mail']);
        $account = ClientAccount::query()->where('email', $data['email'])->first();
        if ($account?->isUsable()) {
            rescue(fn () => $account->notify(new PortalLinkNotification($account->issueSetupLink(now()->addHour()), false)));
        }

        return response()->json(['message' => 'Si un compte utilise cette adresse, un lien pour choisir un nouveau mot de passe vient de lui être envoyé.']);
    }

    /** POST /api/v1/portal/auth/password — `token` du lien reçu, `password`, `password_confirmation` ; connecte la personne. */
    public function password(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:100'],
            'password' => ['required', 'string', 'confirmed', PasswordRule::min(10)->letters()->numbers()],
        ], ['password.confirmed' => 'Les deux mots de passe ne correspondent pas.'], ['password' => 'mot de passe']);

        $account = ClientAccount::findBySetupToken($data['token']);
        if (! $account?->isUsable()) {
            throw ValidationException::withMessages(['token' => ["Ce lien n'est plus valable. Demandez-en un nouveau."]]);
        }
        $account->forceFill(['password' => $data['password'], 'setup_token' => null, 'setup_expires_at' => null])->save();
        // Toutes les sessions ouvertes sont fermées
        $account->tokens()->delete();

        return $this->session($account);
    }

    /** GET /api/v1/portal/me */
    public function me(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->present($request->user())]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json(['message' => 'Déconnecté.']);
    }

    private function session(ClientAccount $account): JsonResponse
    {
        $expiresAt = now()->addDays(self::TOKEN_DAYS);
        $token = $account->createToken('Espace client', ['portal'], $expiresAt);
        $account->forceFill(['last_login_at' => now()])->save();

        return response()->json([
            'token' => $token->plainTextToken,
            'expires_at' => $expiresAt->toIso8601String(),
            'account' => $this->present($account),
        ]);
    }

    /** @return array<string, mixed> */
    private function present(ClientAccount $account): array
    {
        $company = Company::current();

        return [
            'name' => $account->name,
            'email' => $account->email,
            'client' => ['name' => $account->client->name],
            'company' => ['name' => $company->name, 'phone' => $company->phone, 'email' => $company->email],
            'currency' => Settings::get('currency'),
        ];
    }
}
