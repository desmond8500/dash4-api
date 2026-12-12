<?php

namespace App\Support\BrandHub;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Dépôt GitHub du Brand Hub, par l'API « Git Data » : blobs binaires, arbre basé sur l'arbre courant,
 * un seul commit pour les ressources et le catalogue, puis avance non forcée de la branche.
 * Le jeton reste sur le serveur ; il n'apparaît ni dans les réponses ni dans les journaux.
 */
class GitHubRepository
{
    public function __construct(
        private readonly string $token,
        public readonly string $repository,
        public readonly string $branch,
        private readonly string $apiUrl = 'https://api.github.com',
        private readonly string $committerName = 'TYTO Brand Hub',
        private readonly string $committerEmail = 'brandhub@yonkou.info',
    ) {}

    public static function configured(): bool
    {
        return filled(config('brandhub.github.token')) && filled(config('brandhub.github.repository'));
    }

    public static function fromConfig(): self
    {
        if (! self::configured()) {
            throw new BrandHubException(503, 'PUBLISHING_NOT_CONFIGURED', 'Publication indisponible : le dépôt GitHub du Brand Hub n\'est pas configuré sur le serveur.');
        }

        return new self(
            (string) config('brandhub.github.token'),
            (string) config('brandhub.github.repository'),
            (string) config('brandhub.github.branch'),
            rtrim((string) config('brandhub.github.api_url'), '/'),
            (string) config('brandhub.github.committer_name'),
            (string) config('brandhub.github.committer_email'),
        );
    }

    private function http(): PendingRequest
    {
        return Http::withToken($this->token)
            ->acceptJson()
            ->withHeaders(['X-GitHub-Api-Version' => '2022-11-28', 'User-Agent' => 'dash4-brand-hub'])
            ->baseUrl($this->apiUrl.'/repos/'.$this->repository)
            ->timeout(120);
    }

    private function call(string $method, string $uri, array $data = [], bool $allowFailure = false): Response
    {
        try {
            $response = $this->http()->send($method, $uri, $method === 'GET' ? ['query' => $data] : ['json' => $data]);
        } catch (ConnectionException) {
            throw new BrandHubException(502, 'GITHUB_UNAVAILABLE', 'GitHub ne répond pas ; réessayer plus tard.');
        }
        if ($response->failed() && ! $allowFailure) {
            $status = $response->status();
            throw match (true) {
                in_array($status, [401, 403], true) => new BrandHubException(502, 'GITHUB_ACCESS_DENIED', 'Accès au dépôt GitHub refusé : vérifier le jeton du serveur (droit Contents: write).'),
                $status === 404 => new BrandHubException(502, 'GITHUB_NOT_FOUND', 'Dépôt ou branche GitHub introuvable.'),
                default => new BrandHubException(502, 'GITHUB_UNAVAILABLE', "GitHub a répondu $status ; réessayer plus tard."),
            };
        }

        return $response;
    }

    /**
     * État actuel de la branche : commit de tête, arbre, empreintes des fichiers, catalogue.
     *
     * @return array{head: string, tree_sha: string, tree: array<string, string>, catalogue: list<array<string, mixed>>}
     */
    public function snapshot(): array
    {
        $head = (string) $this->call('GET', 'git/ref/heads/'.$this->branch)->json('object.sha');
        $treeSha = (string) $this->call('GET', 'git/commits/'.$head)->json('tree.sha');
        $treeResponse = $this->call('GET', 'git/trees/'.$treeSha, ['recursive' => '1']);
        if ($treeResponse->json('truncated')) {
            throw new BrandHubException(502, 'GITHUB_TREE_TRUNCATED', 'Arbre du dépôt trop grand pour être lu en une fois.');
        }

        $tree = [];
        foreach ((array) $treeResponse->json('tree') as $node) {
            if (($node['type'] ?? null) === 'blob') {
                $tree[$node['path']] = $node['sha'];
            }
        }

        return ['head' => $head, 'tree_sha' => $treeSha, 'tree' => $tree, 'catalogue' => $this->readList($tree, 'public/catalogue.json')];
    }

    /** Lit un fichier JSON « liste » de l'arbre (absent → liste vide). */
    public function readList(array $tree, string $path): array
    {
        if (! isset($tree[$path])) {
            return [];
        }
        $raw = base64_decode((string) $this->call('GET', 'git/blobs/'.$tree[$path])->json('content'), false);
        $list = json_decode((string) $raw, true);
        if (! is_array($list) || ! array_is_list($list)) {
            throw BrandHubException::conflict('CATALOGUE_INVALID', "$path du dépôt n'est pas une liste JSON valide : écriture suspendue.");
        }

        return $list;
    }

    /**
     * Met à jour des fichiers texte en un commit, avec relecture si la branche a bougé.
     * $build reçoit l'état (snapshot) et renvoie [chemin => contenu, …] et un résultat libre.
     *
     * @param  callable(array): array{0: array<string, string>, 1: mixed}  $build
     * @return array{commit: string, result: mixed}
     */
    public function updateFiles(callable $build, string $message, int $attempts = 3): array
    {
        for ($i = 0; $i < $attempts; $i++) {
            $snapshot = $this->snapshot();
            [$files, $result] = $build($snapshot);
            $expected = [];
            foreach ($files as $path => $content) {
                $expected[$path] = $this->createBlob($content);
            }
            $commit = $this->commit($snapshot['head'], $snapshot['tree_sha'], $expected, $message);
            if ($this->moveBranch($commit['commit'])) {
                $this->verify($commit['commit'], $commit['tree'], $expected);

                return ['commit' => $commit['commit'], 'result' => $result];
            }
        }

        throw BrandHubException::conflict('CONCURRENT_UPDATE', 'La branche a été modifiée pendant l\'écriture ; réessayer.');
    }

    /** Envoie un fichier tel quel (octets originaux) et vérifie l'empreinte rendue par GitHub. */
    public function createBlob(string $content, ?string $expectedSha = null): string
    {
        $sha = (string) $this->call('POST', 'git/blobs', ['content' => base64_encode($content), 'encoding' => 'base64'])->json('sha');
        $expectedSha ??= GitBlob::sha($content);
        if ($sha !== $expectedSha) {
            throw new BrandHubException(502, 'GITHUB_CHECKSUM_MISMATCH', 'Empreinte du fichier différente après envoi à GitHub : publication annulée.');
        }

        return $sha;
    }

    /** Arbre + commit à partir de l'arbre courant ; renvoie l'empreinte du commit (branche non modifiée). */
    public function commit(string $parent, string $baseTree, array $files, string $message): array
    {
        $entries = [];
        foreach ($files as $path => $sha) {
            $entries[] = ['path' => $path, 'mode' => '100644', 'type' => 'blob', 'sha' => $sha];
        }
        $tree = (string) $this->call('POST', 'git/trees', ['base_tree' => $baseTree, 'tree' => $entries])->json('sha');
        $commit = (string) $this->call('POST', 'git/commits', [
            'message' => $message,
            'tree' => $tree,
            'parents' => [$parent],
            'author' => ['name' => $this->committerName, 'email' => $this->committerEmail],
        ])->json('sha');

        return ['commit' => $commit, 'tree' => $tree];
    }

    /** Avance non forcée de la branche ; false si quelqu'un a publié entre-temps. */
    public function moveBranch(string $commit): bool
    {
        $response = $this->call('PATCH', 'git/refs/heads/'.$this->branch, ['sha' => $commit, 'force' => false], allowFailure: true);
        if ($response->successful()) {
            return true;
        }
        if (in_array($response->status(), [409, 422], true)) {
            return false;
        }
        throw new BrandHubException(502, 'GITHUB_UNAVAILABLE', "GitHub a refusé la mise à jour de la branche ({$response->status()}).");
    }

    /** Contrôle après publication : la branche pointe sur le commit et chaque chemin a l'empreinte attendue. */
    public function verify(string $commit, string $tree, array $expected): void
    {
        $head = (string) $this->call('GET', 'git/ref/heads/'.$this->branch)->json('object.sha');
        $nodes = [];
        foreach ((array) $this->call('GET', 'git/trees/'.$tree, ['recursive' => '1'])->json('tree') as $node) {
            $nodes[$node['path']] = $node['sha'];
        }
        $wrong = array_keys(array_filter($expected, fn ($sha, $path) => ($nodes[$path] ?? null) !== $sha, ARRAY_FILTER_USE_BOTH));
        if ($wrong || ($head !== $commit && ! $this->isAncestor($commit, $head))) {
            throw new BrandHubException(502, 'GITHUB_VERIFICATION_FAILED', 'Vérification du commit impossible.', $wrong);
        }
    }

    private function isAncestor(string $commit, string $head): bool
    {
        $status = $this->call('GET', "compare/$commit...$head", [], allowFailure: true)->json('status');

        return in_array($status, ['ahead', 'identical'], true);
    }
}
