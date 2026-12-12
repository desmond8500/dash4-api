<?php

namespace App\Http\Controllers\Api\V1\BrandHub;

use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateBrandHubToken;
use App\Models\BrandHubToken;
use App\Support\BrandHub\Mcp\McpServer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Point d'entrée MCP du Brand Hub (Streamable HTTP, sans état). Connexion :
 *  - adresse secrète POST /brand-hub/mcp/<BRAND_HUB_MCP_KEY> (ChatGPT : « sans authentification ») ;
 *  - POST /brand-hub/mcp avec Authorization: Bearer <jeton ou clé partagée> ;
 *  - POST /brand-hub/mcp sans rien si BRAND_HUB_ACCESS l'ouvre (open : tout ; read : outils de lecture).
 */
class BrandHubMcpController extends Controller
{
    public function handle(Request $request, McpServer $server, ?string $key = null): JsonResponse|Response
    {
        $token = $this->token($request, $key);
        if ($token === false) {
            return response()->json(McpServer::error(null, -32001, 'Adresse ou jeton refusé.'), 401);
        }

        $message = json_decode($request->getContent(), true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return response()->json(McpServer::error(null, -32700, 'JSON illisible.'), 400);
        }

        // Lots JSON-RPC (anciennes versions du protocole) : traités un par un
        if (is_array($message) && array_is_list($message) && $message !== []) {
            $responses = array_values(array_filter(array_map(fn ($m) => $server->handle($m, $token), $message)));

            return $responses ? response()->json($responses) : response()->noContent(202);
        }

        $response = $server->handle($message, $token);

        return $response === null ? response('', 202) : response()->json($response, 200, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** Ce point d'entrée ne propose pas de flux SSE (GET) ni de session (DELETE). */
    public function notAllowed(): Response
    {
        return response('', 405)->header('Allow', 'POST');
    }

    /** Jeton du client ; null = anonyme autorisé (mode read/open, contrôlé par outil) ; false = refusé. */
    private function token(Request $request, ?string $key): BrandHubToken|false|null
    {
        if ($key !== null) {
            $expected = (string) config('brandhub.mcp_path_key');

            return strlen($expected) >= 32 && hash_equals($expected, $key) ? BrandHubToken::mcpKey() : false;
        }
        if ($plain = $request->bearerToken()) {
            return AuthenticateBrandHubToken::resolve($plain) ?? false;
        }

        return match (config('brandhub.access')) {
            'open' => BrandHubToken::openAccess(),
            'read' => null,
            default => false,
        };
    }
}
