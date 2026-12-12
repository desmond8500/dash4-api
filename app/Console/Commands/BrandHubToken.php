<?php

namespace App\Console\Commands;

use App\Models\BrandHubToken as Token;
use Illuminate\Console\Command;

/**
 * Jetons d'envoi du Brand Hub : création (affiché une seule fois), liste, révocation.
 * Le jeton en clair n'est jamais stocké ; le transmettre par un canal sûr, jamais dans un dépôt ni un chat.
 */
class BrandHubToken extends Command
{
    protected $signature = 'brand-hub:token
        {action : create, list ou revoke}
        {name? : nom du jeton (create) ou identifiant (revoke)}
        {--dry-run-only : le jeton peut contrôler un envoi mais pas publier}';

    protected $description = 'Jetons d\'envoi des maquettes au TYTO Brand Hub';

    public function handle(): int
    {
        return match ($this->argument('action')) {
            'create' => $this->create(),
            'list' => $this->list(),
            'revoke' => $this->revoke(),
            default => $this->fail('Action inconnue : create, list ou revoke.'),
        };
    }

    private function create(): int
    {
        $name = (string) ($this->argument('name') ?: 'Envoi des maquettes');
        [$token, $plain] = Token::issue($name, ! $this->option('dry-run-only'));
        $this->info("Jeton n° {$token->id} « {$token->name} » créé".($token->can_publish ? '' : ' (contrôle seulement)').'.');
        $this->line('Copiez-le maintenant, il ne sera plus affiché :');
        $this->line($plain);

        return self::SUCCESS;
    }

    private function list(): int
    {
        $this->table(['N°', 'Nom', 'Publication', 'Dernier usage', 'Révoqué le'], Token::query()->orderBy('id')->get()->map(fn (Token $t) => [
            $t->id, $t->name, $t->can_publish ? 'oui' : 'contrôle seulement', $t->last_used_at?->format('d/m/Y H:i') ?? '—', $t->revoked_at?->format('d/m/Y H:i') ?? '—',
        ]));

        return self::SUCCESS;
    }

    private function revoke(): int
    {
        $token = Token::find($this->argument('name'));
        if (! $token) {
            return $this->fail('Jeton introuvable (indiquer son numéro : brand-hub:token list).');
        }
        $token->update(['revoked_at' => now()]);
        $this->info("Jeton n° {$token->id} révoqué.");

        return self::SUCCESS;
    }
}
