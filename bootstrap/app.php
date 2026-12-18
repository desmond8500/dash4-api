<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Derrière le proxy d'alwaysdata : faire confiance aux en-têtes X-Forwarded-*
        $middleware->trustProxies(at: '*');

        // Limite de débit « api » (définie dans AppServiceProvider) sur toutes les routes /api
        $middleware->throttleApi();

        // Serveur local de secours (Dash4 Desktop) : consultation seule quand DASH4_READ_ONLY=true
        $middleware->api(append: [\App\Http\Middleware\LocalReadOnlyMode::class]);

        // API seule : pas de page de connexion vers laquelle rediriger, on répond 401 en JSON
        $middleware->redirectGuestsTo(fn () => null);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Brand Hub : erreurs au format du contrat {"error":{"code","message","details"}}
        $exceptions->render(function (\Illuminate\Http\Exceptions\PostTooLargeException $e, Request $request) {
            if ($request->is('api/v1/brand-hub/*')) {
                return (new \App\Support\BrandHub\BrandHubException(413, 'PAYLOAD_TOO_LARGE', 'Requête trop volumineuse pour le serveur.'))->render();
            }
        });
        $exceptions->render(function (\Throwable $e, Request $request) {
            if (! $request->is('api/v1/brand-hub/*') || $e instanceof \App\Support\BrandHub\BrandHubException
                || $e instanceof \Illuminate\Http\Exceptions\HttpResponseException || $e instanceof \Illuminate\Validation\ValidationException) {
                return null; // réponses déjà prêtes (limite de débit…) ou erreurs propres au contrat
            }
            if ($e instanceof \Symfony\Component\HttpKernel\Exception\NotFoundHttpException) {
                return (new \App\Support\BrandHub\BrandHubException(404, 'NOT_FOUND', 'Route inconnue.'))->render();
            }
            if ($e instanceof \Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException) {
                return (new \App\Support\BrandHub\BrandHubException(405, 'METHOD_NOT_ALLOWED', 'Méthode non autorisée.'))->render();
            }
            if ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
                return (new \App\Support\BrandHub\BrandHubException($e->getStatusCode(), 'HTTP_ERROR', $e->getMessage() ?: 'Requête refusée.'))->render();
            }

            return (new \App\Support\BrandHub\BrandHubException(500, 'INTERNAL_ERROR', 'Erreur interne.'))->render();
        });
    })->create();
