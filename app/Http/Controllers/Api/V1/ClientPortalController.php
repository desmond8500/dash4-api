<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\ReceptionStatus;
use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\ClientAccount;
use App\Models\Document;
use App\Models\Invoice;
use App\Models\Journal;
use App\Models\PortalMessage;
use App\Models\Project;
use App\Models\Quote;
use App\Models\ReceptionReport;
use App\Notifications\PortalLinkNotification;
use App\Notifications\PortalReplyNotification;
use App\Support\Attachable;
use App\Support\Portal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Espace client, côté équipe : comptes des clients (`users.manage`), ce qui leur est montré (droit de modifier la fiche)
 * et réponses à leurs questions sur les devis.
 */
class ClientPortalController extends Controller
{
    private const VISIBLE = [
        'projects' => Project::class, 'journals' => Journal::class, 'documents' => Document::class,
        'reception-reports' => ReceptionReport::class, 'invoices' => Invoice::class,
    ];

    /** GET /api/v1/clients/{client}/portal — comptes, et nombre d'éléments que le client voit. */
    public function show(Request $request, Client $client): JsonResponse
    {
        $this->ensureManager($request);

        return response()->json(['data' => [
            'url' => config('dash4.web_url').'/client',
            'accounts' => ClientAccount::query()->where('client_id', $client->id)->orderBy('name')->get()->map(fn ($a) => $this->present($a)),
            'visible' => [
                'quotes' => Portal::quotes($client)->count(),
                'projects' => Portal::projects($client)->count(),
                'invoices' => Portal::invoices($client)->count(),
            ],
        ]]);
    }

    /** POST /api/v1/clients/{client}/portal-accounts — `name`, `email`, `contact_id` ; envoie l'invitation. */
    public function store(Request $request, Client $client): JsonResponse
    {
        $this->ensureManager($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('client_accounts', 'email')],
            'contact_id' => ['nullable', 'integer', Rule::exists('contacts', 'id')->where('client_id', $client->id)],
        ], ['email.unique' => 'Cette adresse a déjà un accès à un espace client.'], ['name' => 'nom', 'email' => 'adresse e-mail', 'contact_id' => 'contact']);

        $account = new ClientAccount([...$data, 'client_id' => $client->id]);
        $account->created_by = $request->user()->id;
        $account->save();
        $this->log($request, $client, "Accès à l'espace client ouvert pour {$account->email}");

        return $this->invited($account, 201);
    }

    /** PATCH /api/v1/portal-accounts/{account} — `name`, `is_active`. Désactiver ferme ses sessions. */
    public function update(Request $request, ClientAccount $account): JsonResponse
    {
        $this->ensureManager($request);
        $account->update($request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
        ], [], ['name' => 'nom']));
        if (! $account->is_active) {
            $account->tokens()->delete();
            $account->forceFill(['setup_token' => null, 'setup_expires_at' => null])->save();
        }
        if ($account->wasChanged('is_active')) {
            $this->log($request, $account->client, "Accès à l'espace client ".($account->is_active ? 'réactivé' : 'désactivé')." pour {$account->email}");
        }

        return response()->json(['data' => $this->present($account)]);
    }

    /** POST /api/v1/portal-accounts/{account}/invite — nouveau lien pour choisir un mot de passe. */
    public function invite(Request $request, ClientAccount $account): JsonResponse
    {
        $this->ensureManager($request);
        abort_unless($account->isUsable(), 422, "Réactivez l'accès avant d'envoyer une invitation.");

        return $this->invited($account, 200);
    }

    public function destroy(Request $request, ClientAccount $account): JsonResponse
    {
        $this->ensureManager($request);
        $account->tokens()->delete();
        $this->log($request, $account->client, "Accès à l'espace client supprimé pour {$account->email}");
        $account->delete();

        return response()->json(['message' => 'Accès supprimé.']);
    }

    /** PUT /api/v1/client-visibility/{type}/{id} — `visible` : montrer ou cacher au client. */
    public function visibility(Request $request, string $type, int $id): JsonResponse
    {
        $visible = $request->validate(['visible' => ['required', 'boolean']])['visible'];
        abort_unless(isset(self::VISIBLE[$type]), 404);
        abort_if($request->user()->isTechnician(), 403, 'Un technicien ne choisit pas ce que voit le client.');
        $record = self::VISIBLE[$type]::query()->findOrFail($id);

        if ($record instanceof Document) {
            $parent = $record->documentable;
            abort_unless($parent instanceof Project, 422, "Seuls les documents d'un projet se montrent dans l'espace client.");
            Attachable::authorizeAdd($request->user(), $parent);
        } else {
            $this->authorize('update', $record);
        }
        if ($visible) {
            abort_if($record instanceof Invoice && $record->isDraft(), 422, 'Émettez la facture avant de la montrer au client.');
            abort_if($record instanceof Project && ! $record->client_id, 422, "Ce projet n'a pas de client.");
            abort_if($record instanceof Journal && ! $record->project_id, 422, "Rattachez le rapport à un projet pour le montrer au client.");
            abort_if($record instanceof ReceptionReport && $record->status === ReceptionStatus::Draft, 422, 'Ce PV est encore un brouillon.');
        }
        $record->forceFill(['client_visible' => (bool) $visible])->save();

        return response()->json(['data' => ['client_visible' => $record->client_visible]]);
    }

    /** GET /api/v1/quotes/{quote}/client-messages — lus par l'équipe dès l'ouverture. */
    public function messages(Quote $quote): JsonResponse
    {
        $this->authorize('view', $quote);
        PortalMessage::query()->where('quote_id', $quote->id)->where('from_client', true)->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['data' => $this->thread($quote)]);
    }

    /** POST /api/v1/quotes/{quote}/client-messages — `body`. Le client est prévenu par e-mail. */
    public function reply(Request $request, Quote $quote): JsonResponse
    {
        $this->authorize('view', $quote);
        $this->authorize('update', $quote);
        $data = $request->validate(['body' => ['required', 'string', 'max:3000']], [], ['body' => 'message']);
        $quote->loadMissing('client');
        abort_unless($quote->client && Portal::quotes($quote->client)->whereKey($quote->id)->exists(), 422, "Le client ne voit pas ce devis dans son espace : envoyez-le d'abord.");

        $message = new PortalMessage(['from_client' => false, 'user_id' => $request->user()->id, 'author_name' => $request->user()->full_name, 'body' => $data['body']]);
        $message->quote()->associate($quote)->save();

        // Les personnes qui ont écrit sur ce devis ; à défaut, tous les accès actifs du client
        $accounts = ClientAccount::query()->where('client_id', $quote->client_id)->where('is_active', true)->whereNotNull('password')->get();
        $writers = PortalMessage::query()->where('quote_id', $quote->id)->whereNotNull('client_account_id')->pluck('client_account_id');
        $concerned = $accounts->whereIn('id', $writers);
        foreach ($concerned->isNotEmpty() ? $concerned : $accounts as $account) {
            rescue(fn () => $account->notify(new PortalReplyNotification($message)));
        }

        return response()->json(['data' => $this->thread($quote)], 201);
    }

    private function thread(Quote $quote): \Illuminate\Support\Collection
    {
        return PortalMessage::query()->where('quote_id', $quote->id)->orderBy('id')->get()->map(fn (PortalMessage $m) => $m->present());
    }

    /** Envoie le lien ; il est aussi renvoyé une fois, pour le transmettre autrement (WhatsApp…) si l'e-mail n'arrive pas. */
    private function invited(ClientAccount $account, int $status): JsonResponse
    {
        $url = $account->issueSetupLink(now()->addDays(7));
        $sent = rescue(function () use ($account, $url) {
            $account->notify(new PortalLinkNotification($url, true));

            return true;
        }, false);
        $account->forceFill(['invited_at' => now()])->save();

        return response()->json(['data' => [...$this->present($account), 'invite_url' => $url, 'email_sent' => $sent]], $status);
    }

    private function ensureManager(Request $request): void
    {
        abort_unless($request->user()->can('users.manage') && ! $request->user()->isTechnician(), 403, "Vous n'avez pas le droit de gérer les accès des clients.");
    }

    private function log(Request $request, ?Client $client, string $text): void
    {
        $log = activity('users')->causedBy($request->user());
        ($client ? $log->performedOn($client) : $log)->log($text);
    }

    /** @return array<string, mixed> */
    private function present(ClientAccount $a): array
    {
        return [
            'id' => $a->id,
            'name' => $a->name,
            'email' => $a->email,
            'contact_id' => $a->contact_id,
            'is_active' => $a->is_active,
            // A déjà choisi son mot de passe
            'activated' => $a->password !== null,
            'invited_at' => $a->invited_at?->toIso8601String(),
            'last_login_at' => $a->last_login_at?->toIso8601String(),
        ];
    }
}
