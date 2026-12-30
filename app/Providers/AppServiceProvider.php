<?php

namespace App\Providers;

use App\Models\Article;
use App\Models\Brand;
use App\Models\Building;
use App\Models\Client;
use App\Models\Equipment;
use App\Models\InstalledSystem;
use App\Models\Plan;
use App\Models\Quantity;
use App\Models\ReceptionReport;
use App\Models\Sheet;
use App\Policies\SitePartPolicy;
use App\Models\Comment;
use App\Models\Contract;
use App\Models\ClientRequest;
use App\Models\Contact;
use App\Models\DeliveryNote;
use App\Models\Document;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Journal;
use App\Models\JournalSection;
use App\Models\TechShare;
use App\Models\Link;
use App\Models\Note;
use App\Models\Project;
use App\Models\Provider;
use App\Models\Purchase;
use App\Models\Quote;
use App\Models\StockMovement;
use App\Models\Task;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // PDF : seuls les caractères utilisés de chaque police sont inclus (un devis passe d'environ 1,2 Mo à quelques centaines de Ko)
        config(['dompdf.options.enable_font_subsetting' => true]);

        // Avancement des systèmes dont un équipement a changé (si la réponse n'a pas déjà fait le calcul)
        $this->app->terminating(fn () => \App\Support\EquipmentProgress::flush());

        // @markdown($texte) : zones de texte mises en forme dans les PDF et les e-mails (HTML échappé)
        \Illuminate\Support\Facades\Blade::directive('markdown', fn (string $expression) => "<?php echo \\App\\Support\\Markdown::html({$expression}); ?>");

        // Préférences : une catégorie de notifications coupée n'est pas envoyée
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Notifications\Events\NotificationSending::class, [\App\Support\Preferences::class, 'filter']);

        // Suivi de chantier : droits du chantier du projet
        foreach ([Building::class, InstalledSystem::class, Equipment::class, ReceptionReport::class, Plan::class, Quantity::class, Sheet::class, \App\Models\Rack::class] as $model) {
            Gate::policy($model, SitePartPolicy::class);
        }

        // Noms courts stockés dans les relations polymorphes (téléphones, e-mails, notes…)
        Relation::morphMap([
            'client' => Client::class,
            'contact' => Contact::class,
            'client_request' => ClientRequest::class,
            'project' => Project::class,
            'quote' => Quote::class,
            'invoice' => Invoice::class,
            'invoice_statement' => \App\Models\InvoiceStatement::class,
            'article' => Article::class,
            'provider' => Provider::class,
            'purchase' => Purchase::class,
            'expense' => Expense::class,
            'task' => Task::class,
            'journal' => Journal::class,
            'journal_section' => JournalSection::class,
            'tech_share' => TechShare::class,
            'brand' => Brand::class,
            'delivery_note' => DeliveryNote::class,
            'stock_movement' => StockMovement::class,
            'note' => Note::class,
            'comment' => Comment::class,
            'building' => Building::class,
            'installed_system' => InstalledSystem::class,
            'equipment' => Equipment::class,
            'reception_report' => ReceptionReport::class,
            'sheet' => Sheet::class,
            'contract' => Contract::class,
            'link' => Link::class,
            'document' => Document::class,
            'message' => \App\Models\Message::class,
            'conversation' => \App\Models\Conversation::class,
            'vehicle' => \App\Models\Vehicle::class,
            'vehicle_paper' => \App\Models\VehiclePaper::class,
            'tool' => \App\Models\Tool::class,
        ]);

        // En développement : erreur si on essaie d'enregistrer un attribut non autorisé
        Model::preventSilentlyDiscardingAttributes(! $this->app->isProduction());

        // Connexion : 5 tentatives par minute pour un même e-mail et une même adresse IP, et 20 par heure
        // pour un même e-mail quelle que soit l'adresse (un attaquant qui change d'IP reste limité)
        RateLimiter::for('login', function (Request $request) {
            $email = strtolower(trim((string) $request->input('email')));

            return [
                Limit::perMinute(5)->by('login:'.$email.'|'.$request->ip()),
                Limit::perHour(20)->by('login-email:'.$email),
            ];
        });

        // Brand Hub : envois limités par jeton (contrat : 10/min), suivi des travaux plus large (sondage toutes les 3 à 5 s)
        $brandHubLimited = fn (Request $request, array $headers) => (new \App\Support\BrandHub\BrandHubException(
            429, 'RATE_LIMITED', 'Trop de requêtes : réessayer après le délai indiqué.', [], (int) ($headers['Retry-After'] ?? 60),
        ))->render()->withHeaders($headers);
        RateLimiter::for('brand-hub-uploads', fn (Request $request) => Limit::perMinute((int) config('brandhub.limits.requests_per_minute'))
            ->by('brand-hub:'.($request->attributes->get('brand_hub_token')?->id ?? $request->ip()))
            ->response($brandHubLimited));
        RateLimiter::for('brand-hub-reads', fn (Request $request) => Limit::perMinute(60)
            ->by('brand-hub-reads:'.($request->attributes->get('brand_hub_token')?->id ?? $request->ip()))
            ->response($brandHubLimited));

        RateLimiter::for('brand-hub-mcp', fn (Request $request) => Limit::perMinute(120)->by('brand-hub-mcp:'.$request->ip()));

        // API : 120 requêtes par minute par utilisateur (ou par IP sans connexion)
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(120)
            ->by($request->user() instanceof \App\Models\ClientAccount ? 'portal:'.$request->user()->id : ($request->user()?->id ?: $request->ip())));

        // Jeton d'un compte client : seulement sur l'espace client ; jeton de l'équipe : partout ailleurs
        \Laravel\Sanctum\Sanctum::authenticateAccessTokensUsing(fn ($token, bool $valid) => $valid
            && ($token->tokenable instanceof \App\Models\ClientAccount) === request()->is('api/v1/portal/*'));
    }
}
