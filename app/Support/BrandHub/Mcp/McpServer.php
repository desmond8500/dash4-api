<?php

namespace App\Support\BrandHub\Mcp;

use App\Models\BrandHubToken;
use App\Support\BrandHub\BrandHubException;
use Throwable;

/**
 * Serveur MCP (Model Context Protocol) du Brand Hub, transport « Streamable HTTP » sans état :
 * un message JSON-RPC par requête POST, réponse en application/json (pas de flux SSE).
 * Méthodes : initialize, ping, tools/list, tools/call ; les notifications reçoivent 202 sans corps.
 */
class McpServer
{
    public const PROTOCOLS = ['2025-06-18', '2025-03-26', '2024-11-05'];

    public function __construct(private readonly BrandHubTools $tools) {}

    /**
     * @return array|null réponse JSON-RPC, ou null pour une notification
     */
    public function handle(mixed $message, ?BrandHubToken $token): ?array
    {
        if (! is_array($message) || ($message['jsonrpc'] ?? null) !== '2.0' || ! is_string($message['method'] ?? null)) {
            return self::error($message['id'] ?? null, -32600, 'Requête JSON-RPC invalide.');
        }
        $id = $message['id'] ?? null;
        $isNotification = ! array_key_exists('id', $message);
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];

        if ($isNotification) {
            return null; // notifications/initialized, notifications/cancelled… : rien à répondre
        }

        try {
            $result = match ($message['method']) {
                'initialize' => $this->initialize($params),
                'ping' => (object) [],
                'tools/list' => ['tools' => $this->tools->definitions()],
                'tools/call' => $this->tools->call((string) ($params['name'] ?? ''), is_array($params['arguments'] ?? null) ? $params['arguments'] : [], $token),
                default => throw new McpError(-32601, "Méthode inconnue : {$message['method']}."),
            };

            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
        } catch (McpError $e) {
            return self::error($id, $e->getCode(), $e->getMessage());
        } catch (BrandHubException $e) {
            // Erreur métier d'un outil : renvoyée comme résultat en erreur, lisible par le modèle
            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => BrandHubTools::errorResult($e)];
        } catch (Throwable $e) {
            report($e);

            return self::error($id, -32603, 'Erreur interne.');
        }
    }

    private function initialize(array $params): array
    {
        $asked = (string) ($params['protocolVersion'] ?? '');

        return [
            'protocolVersion' => in_array($asked, self::PROTOCOLS, true) ? $asked : self::PROTOCOLS[0],
            'capabilities' => ['tools' => ['listChanged' => false]],
            'serverInfo' => ['name' => 'tyto-brand-hub', 'title' => 'TYTO Brand Hub (Dash4)', 'version' => (string) config('brandhub.version')],
            'instructions' => implode("\n", [
                'Bibliothèque des maquettes TYTO de l\'ERP Dash4 (site public https://tytobrand.netlify.app, dépôt GitHub desmond8500/tytobrandhub).',
                'Lire : list_mockups, get_mockup (avec l\'image si besoin), list_annotations.',
                'Les annotations sont le retour de l\'intégration dans Dash4 (écarts, données absentes, demandes) : les consulter avant de produire une nouvelle version de maquette, puis les marquer réglées (update_annotation, resolved_in_version).',
                'Publier : upload_mockup (dry_run d\'abord), puis get_publication jusqu\'à published ou failed. Ne jamais déduire le statut « validated » : seul l\'utilisateur le décide.',
                'Le site est public : aucune donnée client ni secret dans les maquettes ou les annotations. Libellés Dash4 en français (Tâches, Journaux, pas Interventions ni Studios).',
            ]),
        ];
    }

    public static function error(mixed $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }
}
