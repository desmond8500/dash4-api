<?php

use App\Http\Controllers\Api\V1\AccountingController;
use App\Http\Controllers\Api\V1\ArticleController;
use App\Http\Controllers\Api\V1\AssigneeController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BankAccountController;
use App\Http\Controllers\Api\V1\BrandController;
use App\Http\Controllers\Api\V1\BrandHub\BrandHubController;
use App\Http\Controllers\Api\V1\BrandHub\BrandHubLibraryController;
use App\Http\Controllers\Api\V1\BrandHub\BrandHubMcpController;
use App\Http\Middleware\AuthenticateBrandHubToken;
use App\Http\Controllers\Api\V1\ClientController;
use App\Http\Controllers\Api\V1\ClientLogoController;
use App\Http\Controllers\Api\V1\ClientRequestController;
use App\Http\Controllers\Api\V1\ClientRequestConvertController;
use App\Http\Controllers\Api\V1\ClientRequestLinkController;
use App\Http\Controllers\Api\V1\BadgeController;
use App\Http\Controllers\Api\V1\BadgeHolderController;
use App\Http\Controllers\Api\V1\BadgeTemplateController;
use App\Http\Controllers\Api\V1\CommentController;
use App\Http\Controllers\Api\V1\ContractController;
use App\Http\Controllers\Api\V1\ToolController;
use App\Http\Controllers\Api\V1\VehicleController;
use App\Http\Controllers\Api\V1\CompanyController;
use App\Http\Controllers\Api\V1\ContactController;
use App\Http\Controllers\Api\V1\DeliveryNoteController;
use App\Http\Controllers\Api\V1\DocumentController;
use App\Http\Controllers\Api\V1\EmailSignatureController;
use App\Http\Controllers\Api\V1\ExpenseCategoryController;
use App\Http\Controllers\Api\V1\ExpenseController;
use App\Http\Controllers\Api\V1\ExpenseSpaceController;
use App\Http\Controllers\Api\V1\InboundEmailController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\DoeController;
use App\Http\Controllers\Api\V1\InstalledSystemController;
use App\Http\Controllers\Api\V1\PlanController;
use App\Http\Controllers\Api\V1\PlanIconController;
use App\Http\Controllers\Api\V1\QuantityController;
use App\Http\Controllers\Api\V1\InternController;
use App\Http\Controllers\Api\V1\InvoiceController;
use App\Http\Controllers\Api\V1\JournalController;
use App\Http\Controllers\Api\V1\LinkController;
use App\Http\Controllers\Api\V1\NoteController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\PrinterController;
use App\Http\Controllers\Api\V1\ProjectController;
use App\Http\Controllers\Api\V1\ProjectLogoController;
use App\Http\Controllers\Api\V1\ProviderController;
use App\Http\Controllers\Api\V1\PurchaseController;
use App\Http\Controllers\Api\V1\QuoteController;
use App\Http\Controllers\Api\V1\QuoteSiteController;
use App\Http\Controllers\Api\V1\QuoteEmailController;
use App\Http\Controllers\Api\V1\QuoteLineController;
use App\Http\Controllers\Api\V1\QuoteMoneyController;
use App\Http\Controllers\Api\V1\QuoteSectionController;
use App\Http\Controllers\Api\V1\QuoteTemplateController;
use App\Http\Controllers\Api\V1\ReceptionReportController;
use App\Http\Controllers\Api\V1\RoleController;
use App\Http\Controllers\Api\V1\SettingsController;
use App\Http\Controllers\Api\V1\StockLogoController;
use App\Http\Controllers\Api\V1\StockMovementController;
use App\Http\Controllers\Api\V1\StorageLocationController;
use App\Http\Controllers\Api\V1\ScanController;
use App\Http\Controllers\Api\V1\SheetController;
use App\Http\Controllers\Api\V1\SiteController;
use App\Http\Controllers\Api\V1\TaskController;
use App\Http\Controllers\Api\V1\TechAccessRequestController;
use App\Http\Controllers\Api\V1\TechShareController;
use App\Http\Controllers\Api\V1\TransactionController;
use App\Http\Controllers\Api\V1\UserController;
use App\Http\Controllers\Api\V1\BackupController;
use App\Http\Controllers\Api\V1\ConversationController;
use App\Http\Controllers\Api\V1\CvController;
use App\Http\Controllers\Api\V1\PasswordResetController;
use App\Http\Controllers\Api\V1\ProfileController;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\ReplaySafe;
use App\Support\Attachable;
use Illuminate\Support\Facades\Route;

/*
| API Dash4 — version 1. Toutes les routes sont préfixées par /api/v1.
| Authentification : jeton Bearer (Laravel Sanctum).
*/

Route::prefix('v1')->name('api.v1.')->group(function () {
    Route::get('health', fn () => response()->json([
        'status' => 'ok',
        'app' => config('app.name'),
        'mode' => config('dash4.read_only') ? 'local' : 'online',
        'time' => now()->toIso8601String(),
    ]))->name('health');

    // TYTO Brand Hub — envoi des maquettes (jeton d'envoi dédié, pas de compte Dash4) : docs/BRAND_HUB_UPLOAD_API.md
    Route::prefix('brand-hub')->name('brand-hub.')->group(function () {
        Route::get('health', [BrandHubController::class, 'health'])->name('health');
        // Serveur MCP (ChatGPT, Claude…) : authentification gérée par le contrôleur (adresse secrète, jeton ou accès libre)
        Route::post('mcp/{key?}', [BrandHubMcpController::class, 'handle'])->middleware('throttle:brand-hub-mcp')->name('mcp');
        Route::match(['get', 'delete'], 'mcp/{key?}', [BrandHubMcpController::class, 'notAllowed']);
        Route::middleware(AuthenticateBrandHubToken::class)->group(function () {
            Route::post('assets', [BrandHubController::class, 'storeAsset'])->middleware('throttle:brand-hub-uploads')->name('assets.store');
            Route::post('batches', [BrandHubController::class, 'storeBatch'])->middleware('throttle:brand-hub-uploads')->name('batches.store');
            Route::get('jobs/{job}', [BrandHubController::class, 'showJob'])->middleware('throttle:brand-hub-reads')->name('jobs.show');
            // Lecture des maquettes publiées et annotations (retour de l'intégration Dash4)
            Route::middleware('throttle:brand-hub-reads')->group(function () {
                Route::get('assets', [BrandHubLibraryController::class, 'index'])->name('assets.index');
                Route::get('assets/{id}', [BrandHubLibraryController::class, 'show'])->name('assets.show');
                Route::get('annotations', [BrandHubLibraryController::class, 'annotations'])->name('annotations.index');
            });
            Route::post('annotations', [BrandHubLibraryController::class, 'store'])->middleware('throttle:brand-hub-uploads')->name('annotations.store');
            Route::patch('annotations/{id}', [BrandHubLibraryController::class, 'update'])->middleware('throttle:brand-hub-uploads')->name('annotations.update');
        });
    });

    // Dernière application Android publiée (le mobile propose la mise à jour, même avant la connexion)
    Route::get('app/mobile-version', \App\Http\Controllers\Api\V1\MobileVersionController::class)->middleware('throttle:60,1')->name('app.mobile-version');

    Route::post('auth/login', [AuthController::class, 'login'])
        ->middleware('throttle:login')
        ->name('auth.login');
    Route::post('auth/forgot-password', [PasswordResetController::class, 'forgot'])->middleware('throttle:5,1');
    Route::post('auth/reset-password', [PasswordResetController::class, 'reset'])->middleware('throttle:10,1');

    // Espace client : comptes `ClientAccount`, jamais ceux de l'équipe
    Route::prefix('portal')->name('portal.')->group(function () {
        Route::post('auth/login', [\App\Http\Controllers\Api\V1\Portal\PortalAuthController::class, 'login'])->middleware('throttle:login');
        Route::post('auth/forgot-password', [\App\Http\Controllers\Api\V1\Portal\PortalAuthController::class, 'forgot'])->middleware('throttle:5,1');
        Route::post('auth/password', [\App\Http\Controllers\Api\V1\Portal\PortalAuthController::class, 'password'])->middleware('throttle:10,1');

        Route::middleware(['auth:sanctum', \App\Http\Middleware\EnsurePortalAccount::class])->controller(\App\Http\Controllers\Api\V1\Portal\PortalController::class)->group(function () {
            Route::get('me', [\App\Http\Controllers\Api\V1\Portal\PortalAuthController::class, 'me']);
            Route::post('auth/logout', [\App\Http\Controllers\Api\V1\Portal\PortalAuthController::class, 'logout']);
            Route::get('overview', 'overview');
            Route::get('projects/{id}', 'project')->whereNumber('id');
            Route::get('quotes/{id}', 'quote')->whereNumber('id');
            Route::post('quotes/{id}/messages', 'ask')->whereNumber('id')->middleware('throttle:10,1');
            // Génération de PDF : coûteuse pour le serveur
            Route::middleware('throttle:30,1')->group(function () {
                Route::get('quotes/{id}/pdf', 'quotePdf')->whereNumber('id');
                Route::get('invoices/{id}/pdf', 'invoicePdf')->whereNumber('id');
                Route::get('reports/{id}/pdf', 'reportPdf')->whereNumber('id');
                Route::get('reception-reports/{id}/pdf', 'receptionPdf')->whereNumber('id');
                Route::get('documents/{id}/download', 'document')->whereNumber('id');
            });
        });
    });

    Route::middleware(['auth:sanctum', EnsureUserIsActive::class, \App\Http\Middleware\ReadOnlyViewer::class])->group(function () {
        Route::get('auth/me', [AuthController::class, 'me'])->name('auth.me');
        Route::post('auth/logout', [AuthController::class, 'logout'])->name('auth.logout');

        // Espace personnel : profil et CV
        Route::patch('me', [ProfileController::class, 'update']);
        Route::post('me/avatar', [ProfileController::class, 'avatar']);
        Route::put('me/password', [ProfileController::class, 'password'])->middleware('throttle:6,1');
        Route::get('me/cvs', [CvController::class, 'index']);
        Route::post('me/cvs', [CvController::class, 'store']);
        Route::get('cvs/{cv}', [CvController::class, 'show']);
        Route::patch('cvs/{cv}', [CvController::class, 'update']);
        Route::delete('cvs/{cv}', [CvController::class, 'destroy']);
        Route::post('cvs/{cv}/duplicate', [CvController::class, 'duplicate']);
        Route::post('cvs/{cv}/photo', [CvController::class, 'photo']);
        Route::post('cvs/{cv}/projects', [CvController::class, 'importProjects']);
        Route::get('cvs/{cv}/pdf', [CvController::class, 'pdf']);
        Route::get('users/{user}/cvs', [CvController::class, 'shared']);

        // Exports comptables (CSV, FEC)
        Route::get('exports', [\App\Http\Controllers\Api\V1\ExportController::class, 'index']);
        Route::get('exports/{type}', [\App\Http\Controllers\Api\V1\ExportController::class, 'download'])->where('type', '[a-z_]+');

        // Sauvegardes (administrateurs)
        Route::get('backups', [BackupController::class, 'index']);
        Route::post('backups', [BackupController::class, 'store']);
        Route::get('backups/{name}', [BackupController::class, 'download'])->where('name', '[A-Za-z0-9.\-]+');
        Route::delete('backups/{name}', [BackupController::class, 'destroy'])->where('name', '[A-Za-z0-9.\-]+');

        // Serveur local de secours (Dash4 Desktop) : copie de la base et des fichiers (administrateurs)
        Route::get('local-server/status', [\App\Http\Controllers\Api\V1\LocalServerController::class, 'status']);
        Route::get('local-server/database', [\App\Http\Controllers\Api\V1\LocalServerController::class, 'database']);
        Route::get('local-server/files', [\App\Http\Controllers\Api\V1\LocalServerController::class, 'files']);
        Route::get('local-server/files/{disk}/{path}', [\App\Http\Controllers\Api\V1\LocalServerController::class, 'file'])
            ->where(['disk' => 'local|public', 'path' => '.+']);

        // Messagerie interne (tous profils ; chacun ne voit que ses conversations)
        Route::get('messaging/users', [ConversationController::class, 'users']);
        Route::get('conversations', [ConversationController::class, 'index']);
        Route::get('conversations/unread', [ConversationController::class, 'unread']);
        Route::post('conversations', [ConversationController::class, 'store']);
        Route::get('conversations/{conversation}', [ConversationController::class, 'show']);
        Route::patch('conversations/{conversation}', [ConversationController::class, 'update']);
        Route::post('conversations/{conversation}/members', [ConversationController::class, 'addMembers']);
        Route::delete('conversations/{conversation}/members/{user}', [ConversationController::class, 'removeMember']);
        Route::get('conversations/{conversation}/messages', [ConversationController::class, 'messages']);
        Route::post('conversations/{conversation}/messages', [ConversationController::class, 'send']);
        Route::post('conversations/{conversation}/read', [ConversationController::class, 'read']);
        Route::patch('messages/{message}', [ConversationController::class, 'updateMessage']);
        Route::delete('messages/{message}', [ConversationController::class, 'destroyMessage']);

        Route::get('roles', [RoleController::class, 'index'])->name('roles.index');
        Route::apiResource('users', UserController::class)->except('destroy');

        Route::apiResource('clients', ClientController::class);
        Route::post('clients/{client}/logo', [ClientLogoController::class, 'store']);
        Route::delete('clients/{client}/logo', [ClientLogoController::class, 'destroy']);
        Route::apiResource('contacts', ContactController::class);

        // Espace client, côté équipe : accès, visibilité, questions sur les devis
        Route::controller(\App\Http\Controllers\Api\V1\ClientPortalController::class)->group(function () {
            Route::get('clients/{client}/portal', 'show');
            Route::post('clients/{client}/portal-accounts', 'store');
            Route::patch('portal-accounts/{account}', 'update');
            Route::post('portal-accounts/{account}/invite', 'invite')->middleware('throttle:10,1');
            Route::delete('portal-accounts/{account}', 'destroy');
            Route::put('client-visibility/{type}/{id}', 'visibility')->whereNumber('id');
            Route::get('quotes/{quote}/client-messages', 'messages');
            Route::post('quotes/{quote}/client-messages', 'reply');
        });

        Route::get('client-requests/summary', [ClientRequestController::class, 'summary'])->name('client-requests.summary');
        Route::apiResource('client-requests', ClientRequestController::class)
            ->parameters(['client-requests' => 'clientRequest']);

        Route::post('client-requests/{clientRequest}/convert', ClientRequestConvertController::class)->name('client-requests.convert');

        Route::apiResource('projects', ProjectController::class);
        // Techniciens affectés à un projet : accès à sa partie chantier seulement
        Route::get('projects/{project}/technicians', [\App\Http\Controllers\Api\V1\ProjectTechnicianController::class, 'index']);
        Route::put('projects/{project}/technicians', [\App\Http\Controllers\Api\V1\ProjectTechnicianController::class, 'update']);
        Route::get('site-projects', [\App\Http\Controllers\Api\V1\ProjectTechnicianController::class, 'sites']);
        // Suivi de chantier : bâtiments, systèmes installés, équipements, avancement, PV de réception
        Route::get('projects/{project}/summary-pdf', \App\Http\Controllers\Api\V1\ProjectSummaryController::class);
        Route::get('projects/{project}/site', [SiteController::class, 'show']);
        Route::post('projects/{project}/buildings', [SiteController::class, 'storeBuilding'])->middleware(ReplaySafe::class);
        Route::patch('buildings/{building}', [SiteController::class, 'updateBuilding']);
        Route::delete('buildings/{building}', [SiteController::class, 'destroyBuilding']);
        Route::post('buildings/{building}/levels', [SiteController::class, 'storeLevel'])->middleware(ReplaySafe::class);
        Route::post('buildings/{building}/levels/generate', [SiteController::class, 'generateLevels'])->middleware(ReplaySafe::class);
        Route::patch('levels/{level}', [SiteController::class, 'updateLevel']);
        Route::delete('levels/{level}', [SiteController::class, 'destroyLevel']);
        Route::post('levels/{level}/rooms', [SiteController::class, 'storeRoom'])->middleware(ReplaySafe::class);
        Route::post('buildings/{building}/rooms/generate', [SiteController::class, 'generateRooms'])->middleware(ReplaySafe::class);
        Route::patch('rooms/{room}', [SiteController::class, 'updateRoom']);
        Route::delete('rooms/{room}', [SiteController::class, 'destroyRoom']);
        Route::get('systems', [SiteController::class, 'systems']);
        Route::post('systems', [SiteController::class, 'storeSystem'])->middleware(ReplaySafe::class);
        Route::patch('systems/{system}', [SiteController::class, 'updateSystem']);
        Route::delete('systems/{system}', [SiteController::class, 'destroySystem']);
        Route::post('projects/{project}/installed-systems', [InstalledSystemController::class, 'store'])->middleware(ReplaySafe::class);
        Route::patch('installed-systems/{installedSystem}', [InstalledSystemController::class, 'update']);
        Route::delete('installed-systems/{installedSystem}', [InstalledSystemController::class, 'destroy']);
        Route::post('installed-systems/{installedSystem}/progress', [InstalledSystemController::class, 'storeProgress']);
        Route::delete('system-progress/{progress}', [InstalledSystemController::class, 'destroyProgress']);
        Route::post('installed-systems/{installedSystem}/equipment', [InstalledSystemController::class, 'storeEquipment']);
        Route::patch('equipment/{equipment}', [InstalledSystemController::class, 'updateEquipment']);
        Route::post('equipment/{equipment}/split', [InstalledSystemController::class, 'splitEquipment']);
        // Baies (racks) du chantier et leurs éléments
        Route::post('projects/{project}/racks', [\App\Http\Controllers\Api\V1\RackController::class, 'store'])->middleware(ReplaySafe::class);
        Route::patch('racks/{rack}', [\App\Http\Controllers\Api\V1\RackController::class, 'update']);
        Route::delete('racks/{rack}', [\App\Http\Controllers\Api\V1\RackController::class, 'destroy']);
        Route::get('racks/{rack}/pdf', [\App\Http\Controllers\Api\V1\RackController::class, 'pdf']);
        Route::post('racks/{rack}/items', [\App\Http\Controllers\Api\V1\RackController::class, 'storeItem']);
        Route::patch('rack-items/{item}', [\App\Http\Controllers\Api\V1\RackController::class, 'updateItem']);
        Route::delete('rack-items/{item}', [\App\Http\Controllers\Api\V1\RackController::class, 'destroyItem']);
        Route::delete('equipment/{equipment}', [InstalledSystemController::class, 'destroyEquipment']);
        Route::get('projects/{project}/reception-reports', [ReceptionReportController::class, 'index']);
        Route::post('projects/{project}/reception-reports', [ReceptionReportController::class, 'store'])->middleware(ReplaySafe::class);
        Route::get('reception-reports/{receptionReport}', [ReceptionReportController::class, 'show']);
        Route::patch('reception-reports/{receptionReport}', [ReceptionReportController::class, 'update']);
        Route::delete('reception-reports/{receptionReport}', [ReceptionReportController::class, 'destroy']);
        Route::post('reception-reports/{receptionReport}/logos/{party}', [ReceptionReportController::class, 'storeLogo']);
        Route::delete('reception-reports/{receptionReport}/logos/{party}', [ReceptionReportController::class, 'destroyLogo']);
        Route::get('reception-reports/{receptionReport}/pdf', [ReceptionReportController::class, 'pdf']);
        Route::get('plans', [PlanController::class, 'all']);
        Route::get('projects/{project}/plans', [PlanController::class, 'index']);
        Route::post('projects/{project}/plans', [PlanController::class, 'store'])->middleware(ReplaySafe::class);
        // Plans DashCAD : création, lecture et enregistrement du projet (révision contre les écrasements)
        // Sans ReplaySafe à la création : le plan garde son `client_uuid`, un renvoi redonne le plan déjà créé
        Route::post('projects/{project}/plans/cad', [PlanController::class, 'storeCad']);
        Route::get('plans/{plan}/cad', [PlanController::class, 'cad']);
        Route::put('plans/{plan}/cad', [PlanController::class, 'saveCad'])->middleware(ReplaySafe::class);
        Route::patch('plans/{plan}', [PlanController::class, 'update']);
        Route::delete('plans/{plan}', [PlanController::class, 'destroy']);
        Route::get('plans/{plan}/file', [PlanController::class, 'file']);
        Route::post('plans/{plan}/markers', [PlanController::class, 'storeMarker']);
        Route::patch('plan-markers/{marker}', [PlanController::class, 'updateMarker']);
        Route::post('plans/{plan}/render', [PlanController::class, 'storeRender']);
        Route::get('plans/{plan}/render/{page}', [PlanController::class, 'render'])->whereNumber('page');
        Route::get('plans/{plan}/pdf', [PlanController::class, 'pdf']);
        // Bibliothèque d'icônes des plans
        Route::get('plan-icons', [PlanIconController::class, 'index']);
        Route::post('plan-icons', [PlanIconController::class, 'store']);
        Route::post('plan-icons/install', [PlanIconController::class, 'install']);
        Route::match(['post', 'patch'], 'plan-icons/{planIcon}', [PlanIconController::class, 'update']);
        Route::delete('plan-icons/{planIcon}', [PlanIconController::class, 'destroy']);
        Route::get('plan-icons/{planIcon}/file', [PlanIconController::class, 'file']);
        Route::delete('plan-markers/{marker}', [PlanController::class, 'destroyMarker']);
        Route::get('projects/{project}/quantities', [QuantityController::class, 'index']);
        Route::post('projects/{project}/quantities', [QuantityController::class, 'store'])->middleware(ReplaySafe::class);
        Route::get('quantities/{quantity}', [QuantityController::class, 'show']);
        Route::patch('quantities/{quantity}', [QuantityController::class, 'update']);
        Route::delete('quantities/{quantity}', [QuantityController::class, 'destroy']);
        Route::post('quantities/{quantity}/quote', [QuantityController::class, 'toQuote'])->middleware(ReplaySafe::class);
        Route::get('quantities/{quantity}/pdf', [QuantityController::class, 'pdf']);
        Route::get('projects/{project}/sheets', [SheetController::class, 'index']);
        Route::post('projects/{project}/sheets', [SheetController::class, 'store'])->middleware(ReplaySafe::class);
        Route::get('sheets/{sheet}', [SheetController::class, 'show']);
        Route::patch('sheets/{sheet}', [SheetController::class, 'update']);
        Route::delete('sheets/{sheet}', [SheetController::class, 'destroy']);
        Route::get('sheets/{sheet}/pdf', [SheetController::class, 'pdf']);
        Route::get('projects/{project}/doe', DoeController::class);
        Route::get('projects/{project}/synoptic', \App\Http\Controllers\Api\V1\SynopticController::class);
        Route::get('projects/{project}/systems-pdf', \App\Http\Controllers\Api\V1\SystemsPdfController::class);

        Route::get('dashboard', [DashboardController::class, 'show']);
        Route::put('dashboard/layout', [DashboardController::class, 'layout']);

        // Badges : modèles (dessin libre recto / verso), personnes, badges (affectation, états, PDF)
        Route::get('badge-templates', [BadgeTemplateController::class, 'index']);
        Route::post('badge-templates', [BadgeTemplateController::class, 'store']);
        Route::get('badge-templates/{template}', [BadgeTemplateController::class, 'show']);
        Route::patch('badge-templates/{template}', [BadgeTemplateController::class, 'update']);
        Route::delete('badge-templates/{template}', [BadgeTemplateController::class, 'destroy']);
        Route::post('badge-templates/{template}/duplicate', [BadgeTemplateController::class, 'duplicate']);
        Route::post('badge-templates/{template}/images/{kind}', [BadgeTemplateController::class, 'storeImage']);
        Route::delete('badge-templates/{template}/images/{kind}', [BadgeTemplateController::class, 'destroyImage']);
        Route::post('badge-templates/{template}/assign', [BadgeTemplateController::class, 'assign']);
        Route::get('badge-templates/{template}/preview', [BadgeTemplateController::class, 'preview']);
        Route::get('badge-holders', [BadgeHolderController::class, 'index']);
        Route::post('badge-holders', [BadgeHolderController::class, 'store']);
        Route::post('badge-holders/import', [BadgeHolderController::class, 'import']);
        Route::post('badge-holders/photos', [BadgeHolderController::class, 'photos']);
        Route::get('badge-holders/{holder}', [BadgeHolderController::class, 'show']);
        Route::patch('badge-holders/{holder}', [BadgeHolderController::class, 'update']);
        Route::delete('badge-holders/{holder}', [BadgeHolderController::class, 'destroy']);
        Route::post('badge-holders/{holder}/photo', [BadgeHolderController::class, 'storePhoto']);
        Route::post('badge-holders/{holder}/merge', [BadgeHolderController::class, 'merge']);
        Route::delete('badge-holders/{holder}/photo', [BadgeHolderController::class, 'destroyPhoto']);
        Route::get('badges', [BadgeController::class, 'list']);
        Route::get('badges/pdf', [BadgeController::class, 'pdf']);
        Route::post('badges/status', [BadgeController::class, 'status']);
        Route::get('badges/{badge}', [BadgeController::class, 'show']);
        Route::patch('badges/{badge}', [BadgeController::class, 'update']);
        Route::delete('badges/{badge}', [BadgeController::class, 'destroy']);
        Route::post('badges/{badge}/photo', [BadgeController::class, 'storePhoto']);
        Route::post('badges/{badge}/replace', [BadgeController::class, 'replace']);
        Route::get('projects/{project}/badges', [BadgeController::class, 'index']);
        Route::post('projects/{project}/badges', [BadgeController::class, 'store']);
        Route::get('projects/{project}/badges/pdf', [BadgeController::class, 'projectPdf']);

        // Contrats et forfaits
        Route::get('flat-rates', [ContractController::class, 'flatRates']);
        Route::post('flat-rates', [ContractController::class, 'storeFlatRate']);
        Route::patch('flat-rates/{flatRate}', [ContractController::class, 'updateFlatRate']);
        Route::delete('flat-rates/{flatRate}', [ContractController::class, 'destroyFlatRate']);
        // Parc automobile
        // Photo principale d'un véhicule ou d'un outil
        Route::post('{type}/{id}/photo', [\App\Http\Controllers\Api\V1\RecordPhotoController::class, 'store'])->whereIn('type', ['vehicles', 'tools', 'projects'])->whereNumber('id');
        Route::delete('{type}/{id}/photo', [\App\Http\Controllers\Api\V1\RecordPhotoController::class, 'destroy'])->whereIn('type', ['vehicles', 'tools', 'projects'])->whereNumber('id');
        // Outillage et prêts
        Route::get('tools/options', [ToolController::class, 'options']);
        Route::get('tool-loans', [ToolController::class, 'loans']);
        Route::apiResource('tools', ToolController::class);
        Route::post('tools/{tool}/loans', [ToolController::class, 'lend']);
        Route::patch('tools/{tool}/loans/{loan}', [ToolController::class, 'updateLoan']);
        Route::delete('tools/{tool}/loans/{loan}', [ToolController::class, 'destroyLoan']);
        Route::post('tools/{tool}/loans/{loan}/return', [ToolController::class, 'returnTool']);
        Route::post('tools/{tool}/loans/{loan}/remind', [ToolController::class, 'remind']);
        Route::get('vehicles/options', [VehicleController::class, 'options']);
        Route::apiResource('vehicles', VehicleController::class);
        Route::post('vehicles/{vehicle}/papers', [VehicleController::class, 'storePaper']);
        Route::patch('vehicles/{vehicle}/papers/{paper}', [VehicleController::class, 'updatePaper']);
        Route::delete('vehicles/{vehicle}/papers/{paper}', [VehicleController::class, 'destroyPaper']);
        Route::post('vehicles/{vehicle}/mileages', [VehicleController::class, 'storeMileage']);
        Route::delete('vehicles/{vehicle}/mileages/{mileage}', [VehicleController::class, 'destroyMileage']);
        Route::post('vehicles/{vehicle}/maintenances', [VehicleController::class, 'storeMaintenance']);
        Route::patch('vehicles/{vehicle}/maintenances/{maintenance}', [VehicleController::class, 'updateMaintenance']);
        Route::delete('vehicles/{vehicle}/maintenances/{maintenance}', [VehicleController::class, 'destroyMaintenance']);

        Route::apiResource('contracts', ContractController::class);
        Route::post('contracts/{contract}/invoice', [ContractController::class, 'invoice']);
        Route::get('contracts/{contract}/pdf', [ContractController::class, 'pdf']);

        Route::post('projects/{project}/logo', [ProjectLogoController::class, 'store']);
        Route::delete('projects/{project}/logo', [ProjectLogoController::class, 'destroy']);

        // Devis : en-tête, statut, duplication, PDF, copie signée, sections et lignes
        Route::apiResource('quotes', QuoteController::class);
        Route::post('quotes/{quote}/status', [QuoteController::class, 'status']);
        Route::post('quotes/{quote}/duplicate', [QuoteController::class, 'duplicate']);
        Route::post('quotes/{quote}/grouped-quotes', [QuoteController::class, 'attachGrouped']);
        Route::delete('quotes/{quote}/grouped-quotes/{child}', [QuoteController::class, 'detachGrouped']);
        Route::post('quotes/{quote}/site-equipment', [QuoteSiteController::class, 'store']);
        Route::get('quotes/{quote}/purchases', [\App\Http\Controllers\Api\V1\QuotePurchaseController::class, 'index']);
        Route::post('quotes/{quote}/purchases', [\App\Http\Controllers\Api\V1\QuotePurchaseController::class, 'store']);
        Route::get('quotes/{quote}/pdf', [QuoteController::class, 'pdf'])->name('quotes.pdf');
        Route::get('quotes/{quote}/quantities', [QuoteController::class, 'quantities'])->name('quotes.quantities');
        Route::post('quotes/{quote}/quantities/lines', [QuoteController::class, 'quantitiesLines']);
        Route::post('quotes/{quote}/signed-copy',[QuoteController::class, 'signedCopy']);
        Route::get('quotes/{quote}/proposal-pdf', [QuoteController::class, 'proposalPdf'])->name('quotes.proposal-pdf');
        Route::get('quotes/{quote}/email-draft', [QuoteEmailController::class, 'draft']);
        Route::post('quotes/{quote}/send', [QuoteEmailController::class, 'send']);
        Route::post('quotes/{quote}/insert-template', [QuoteTemplateController::class, 'insert']);
        Route::post('quotes/{quote}/deposits', [QuoteMoneyController::class, 'storeDeposit']);
        Route::patch('quote-deposits/{deposit}', [QuoteMoneyController::class, 'updateDeposit']);
        Route::delete('quote-deposits/{deposit}', [QuoteMoneyController::class, 'destroyDeposit']);
        Route::post('quotes/{quote}/expenses', [QuoteMoneyController::class, 'storeExpense']);
        Route::post('quote-expenses/{expense}', [QuoteMoneyController::class, 'updateExpense']); // multipart (justificatif)
        Route::delete('quote-expenses/{expense}', [QuoteMoneyController::class, 'destroyExpense']);
        Route::post('quotes/{quote}/delivery-notes', [DeliveryNoteController::class, 'store']);
        Route::patch('delivery-notes/{note}', [DeliveryNoteController::class, 'update']);
        Route::delete('delivery-notes/{note}', [DeliveryNoteController::class, 'destroy']);
        Route::get('delivery-notes/{note}/pdf', [DeliveryNoteController::class, 'pdf'])->name('delivery-notes.pdf');
        Route::get('quote-systems', [QuoteTemplateController::class, 'systems']);
        Route::post('quote-systems', [QuoteTemplateController::class, 'storeSystem']);
        Route::patch('quote-systems/{system}', [QuoteTemplateController::class, 'updateSystem']);
        Route::delete('quote-systems/{system}', [QuoteTemplateController::class, 'destroySystem']);
        Route::get('quote-templates/{template}', [QuoteTemplateController::class, 'show']);
        Route::post('quote-templates', [QuoteTemplateController::class, 'store']);
        Route::patch('quote-templates/{template}', [QuoteTemplateController::class, 'update']);
        Route::delete('quote-templates/{template}', [QuoteTemplateController::class, 'destroy']);
        Route::post('quote-templates/{template}/refresh-from-articles', [QuoteTemplateController::class, 'refreshFromArticles']);
        Route::post('quote-sections/{section}/save-as-template', [QuoteTemplateController::class, 'fromSection']);
        Route::post('quotes/{quote}/sections', [QuoteSectionController::class, 'store']);
        Route::post('quotes/{quote}/sections/order', [QuoteSectionController::class, 'reorder']);
        Route::post('quote-sections/{section}/duplicate', [QuoteSectionController::class, 'duplicate']);
        Route::patch('quote-sections/{section}', [QuoteSectionController::class, 'update']);
        Route::delete('quote-sections/{section}', [QuoteSectionController::class, 'destroy']);
        Route::post('quote-sections/{section}/lines', [QuoteLineController::class, 'store']);
        Route::post('quote-sections/{section}/lines/order', [QuoteLineController::class, 'reorder']);
        Route::patch('quote-lines/{line}', [QuoteLineController::class, 'update']);
        Route::patch('quote-lines/{line}/article', [QuoteLineController::class, 'link']);
        Route::post('quotes/{quote}/link-articles', [QuoteLineController::class, 'linkAll']);
        Route::delete('quote-lines/{line}', [QuoteLineController::class, 'destroy']);

        // Rappels de proximité sur le téléphone : chantiers avec des tâches, fournisseurs avec des achats
        Route::get('nearby-places', [\App\Http\Controllers\Api\V1\NearbyPlaceController::class, 'index']);

        // Stock : marques, fournisseurs, articles, mouvements
        // Outils pratiques (calculs, conversions) et leurs liens avec marques, fournisseurs, articles
        Route::get('practical-tools', [\App\Http\Controllers\Api\V1\PracticalToolController::class, 'index']);
        Route::get('practical-tools/for/{type}/{id}', [\App\Http\Controllers\Api\V1\PracticalToolController::class, 'forRecord'])
            ->where(['type' => 'articles|brands|providers', 'id' => '[0-9]+']);
        Route::post('practical-tools/{tool}/links', [\App\Http\Controllers\Api\V1\PracticalToolController::class, 'store']);
        Route::delete('practical-tool-links/{link}', [\App\Http\Controllers\Api\V1\PracticalToolController::class, 'destroy']);
        Route::apiResource('brands', BrandController::class);
        Route::post('brands/{brand}/logo', [StockLogoController::class, 'storeBrand']);
        Route::delete('brands/{brand}/logo', [StockLogoController::class, 'destroyBrand']);
        Route::apiResource('providers', ProviderController::class);
        Route::post('providers/{provider}/logo', [StockLogoController::class, 'storeProvider']);
        Route::delete('providers/{provider}/logo', [StockLogoController::class, 'destroyProvider']);
        Route::apiResource('storage-locations', StorageLocationController::class)->parameters(['storage-locations' => 'location']);
        Route::get('articles/summary', [ArticleController::class, 'summary'])->name('articles.summary');
        Route::get('articles/import-costs', [ArticleController::class, 'importCosts']);
        Route::apiResource('articles', ArticleController::class);
        Route::post('articles/{article}/duplicate', [ArticleController::class, 'duplicate']);
        Route::get('articles/{article}/image', [ArticleController::class, 'showImage']);
        Route::post('articles/{article}/image', [ArticleController::class, 'storeImage']);
        Route::delete('articles/{article}/image', [ArticleController::class, 'destroyImage']);
        Route::put('articles/{article}/dependencies', [ArticleController::class, 'dependencies']);
        Route::post('articles/{article}/movements', [StockMovementController::class, 'store']);
        // Fournisseurs d'un article (offres : référence, prix, délai) ; le principal donne son prix au coût
        Route::get('articles/{article}/providers', [\App\Http\Controllers\Api\V1\ArticleProviderController::class, 'index']);
        Route::post('articles/{article}/providers', [\App\Http\Controllers\Api\V1\ArticleProviderController::class, 'store']);
        Route::patch('article-providers/{offer}', [\App\Http\Controllers\Api\V1\ArticleProviderController::class, 'update']);
        Route::delete('article-providers/{offer}', [\App\Http\Controllers\Api\V1\ArticleProviderController::class, 'destroy']);
        Route::post('article-providers/{offer}/preferred', [\App\Http\Controllers\Api\V1\ArticleProviderController::class, 'preferred']);
        Route::get('providers/{provider}/articles', [\App\Http\Controllers\Api\V1\ArticleProviderController::class, 'forProvider']);
        Route::get('stock-movements', [StockMovementController::class, 'index']);
        Route::apiResource('purchases', PurchaseController::class);
        Route::post('purchases/{purchase}/lines', [PurchaseController::class, 'addLine']);
        Route::patch('purchase-lines/{line}', [PurchaseController::class, 'updateLine']);
        Route::delete('purchase-lines/{line}', [PurchaseController::class, 'removeLine']);
        Route::post('purchases/{purchase}/price-request', [PurchaseController::class, 'priceRequest']);
        Route::post('purchases/{purchase}/order', [PurchaseController::class, 'order']);
        Route::get('purchases/{purchase}/email-draft', [PurchaseController::class, 'emailDraft']);
        Route::post('purchases/{purchase}/send', [PurchaseController::class, 'send']);
        Route::post('purchases/{purchase}/payments', [PurchaseController::class, 'addPayment']);
        Route::delete('purchase-payments/{payment}', [PurchaseController::class, 'removePayment']);
        Route::post('purchases/{purchase}/cancel', [PurchaseController::class, 'cancel']);
        Route::post('purchases/{purchase}/merge', [PurchaseController::class, 'merge']);
        Route::post('purchases/{purchase}/receive', [PurchaseController::class, 'receive']);
        Route::get('purchases/{purchase}/pdf', [PurchaseController::class, 'pdf'])->name('purchases.pdf');
        Route::post('delivery-notes/{note}/release', [DeliveryNoteController::class, 'release']);
        Route::post('delivery-notes/{note}/restock', [DeliveryNoteController::class, 'restock']);

        // Factures et paiements
        Route::get('invoices/summary', [InvoiceController::class, 'summary'])->name('invoices.summary');
        Route::get('invoices/schedule', [InvoiceController::class, 'schedule']);
        // Relevés de factures : factures émises d'un client dans un seul document
        Route::apiResource('invoice-statements', \App\Http\Controllers\Api\V1\InvoiceStatementController::class);
        Route::get('invoice-statements/{invoiceStatement}/pdf', [\App\Http\Controllers\Api\V1\InvoiceStatementController::class, 'pdf']);
        Route::get('invoice-statements/{invoiceStatement}/email-draft', [\App\Http\Controllers\Api\V1\InvoiceStatementController::class, 'emailDraft']);
        Route::post('invoice-statements/{invoiceStatement}/send', [\App\Http\Controllers\Api\V1\InvoiceStatementController::class, 'send']);
        Route::post('invoice-statements/{invoiceStatement}/deduct-deposits', [\App\Http\Controllers\Api\V1\InvoiceStatementController::class, 'deductDeposits']);
        Route::post('invoice-statements/{invoiceStatement}/payments', [\App\Http\Controllers\Api\V1\InvoiceStatementController::class, 'addPayment']);
        Route::get('invoices/groupable-quotes', [InvoiceController::class, 'groupableQuotes']);
        Route::apiResource('invoices', InvoiceController::class);
        Route::post('invoices/{invoice}/lines', [InvoiceController::class, 'addLine']);
        Route::patch('invoice-lines/{line}', [InvoiceController::class, 'updateLine']);
        Route::delete('invoice-lines/{line}', [InvoiceController::class, 'removeLine']);
        Route::post('invoices/{invoice}/issue', [InvoiceController::class, 'issue']);
        Route::post('invoices/{invoice}/cancel', [InvoiceController::class, 'cancel']);
        Route::post('invoices/{invoice}/deduct-deposits', [InvoiceController::class, 'deductDeposits']);
        Route::post('invoices/{invoice}/payments', [InvoiceController::class, 'addPayment']);
        Route::delete('invoice-payments/{payment}', [InvoiceController::class, 'removePayment']);
        Route::get('invoices/{invoice}/pdf', [InvoiceController::class, 'pdf'])->name('invoices.pdf');
        Route::get('invoices/{invoice}/email-draft', [InvoiceController::class, 'emailDraft']);
        Route::post('invoices/{invoice}/send', [InvoiceController::class, 'send']);
        Route::get('invoices/{invoice}/reminder-draft', [InvoiceController::class, 'reminderDraft']);
        Route::post('invoices/{invoice}/remind', [InvoiceController::class, 'remind']);
        Route::post('invoices/{invoice}/credit-notes', [\App\Http\Controllers\Api\V1\CreditNoteController::class, 'store']);
        Route::get('credit-notes/{creditNote}/pdf', [\App\Http\Controllers\Api\V1\CreditNoteController::class, 'pdf']);

        // Journaux d'intervention
        Route::apiResource('journals', JournalController::class);
        Route::get('journals/{journal}/pdf', [JournalController::class, 'pdf'])->name('journals.pdf');
        Route::apiResource('tech-shares', TechShareController::class);
        Route::post('tech-shares/{tech_share}/read', [TechShareController::class, 'read']);
        Route::post('tech-shares/{tech_share}/expire', [TechShareController::class, 'expire']);
        Route::apiResource('tech-access-requests', TechAccessRequestController::class)->except('update');
        Route::post('tech-access-requests/{tech_access_request}/decide', [TechAccessRequestController::class, 'decide']);
        Route::get('journals/{journal}/email-draft', [JournalController::class, 'emailDraft']);
        Route::post('journals/{journal}/send', [JournalController::class, 'send'])->middleware('throttle:20,1');

        // Boîte mail des demandes ; liens d'une demande vers d'autres fiches
        Route::get('inbound-emails', [InboundEmailController::class, 'index']);
        Route::post('inbound-emails/fetch', [InboundEmailController::class, 'fetch']);
        Route::get('inbound-emails/{email}', [InboundEmailController::class, 'show']);
        Route::post('inbound-emails/{email}/convert', [InboundEmailController::class, 'convert']);
        Route::post('inbound-emails/{email}/ignore', [InboundEmailController::class, 'ignore']);
        Route::get('inbound-emails/{email}/attachments/{index}', [InboundEmailController::class, 'attachment'])->whereNumber('index');
        Route::get('client-request-link-candidates', [ClientRequestLinkController::class, 'candidates']);
        Route::post('client-requests/{clientRequest}/links', [ClientRequestLinkController::class, 'store']);
        Route::delete('client-request-links/{link}', [ClientRequestLinkController::class, 'destroy']);

        // Stagiaires
        Route::get('site-surveys', [\App\Http\Controllers\Api\V1\SiteSurveyController::class, 'index']);
        Route::get('site-surveys/{uuid}', [\App\Http\Controllers\Api\V1\SiteSurveyController::class, 'show']);
        Route::put('site-surveys/{uuid}', [\App\Http\Controllers\Api\V1\SiteSurveyController::class, 'upsert']);
        Route::delete('site-surveys/{uuid}', [\App\Http\Controllers\Api\V1\SiteSurveyController::class, 'destroy']);
        Route::post('site-surveys/{uuid}/quote', [\App\Http\Controllers\Api\V1\SiteSurveyController::class, 'quote']);
        Route::get('interns', [InternController::class, 'index']);
        Route::post('interns', [InternController::class, 'store']);
        Route::get('interns/evaluation-grid', [InternController::class, 'evaluationGrid']);
        Route::get('interns/{intern}', [InternController::class, 'show']);
        Route::patch('interns/{intern}', [InternController::class, 'update']);
        Route::delete('interns/{intern}', [InternController::class, 'destroy']);
        Route::get('interns/{intern}/activities', [InternController::class, 'activities']);
        Route::post('interns/{intern}/activities', [InternController::class, 'storeActivity']);
        Route::get('interns/{intern}/pdf', [InternController::class, 'pdf']);
        Route::patch('intern-activities/{activity}', [InternController::class, 'updateActivity']);
        Route::delete('intern-activities/{activity}', [InternController::class, 'destroyActivity']);

        // Imprimantes réseau : impression par e-mail, scans à classer (rattachés ensuite à une fiche)
        Route::get('printers', [PrinterController::class, 'index']);
        Route::post('printers', [PrinterController::class, 'store']);
        Route::patch('printers/{printer}', [PrinterController::class, 'update']);
        Route::delete('printers/{printer}', [PrinterController::class, 'destroy']);
        Route::post('printers/{printer}/print', [PrinterController::class, 'print'])->middleware('throttle:30,1');
        Route::post('printers/{printer}/test', [PrinterController::class, 'test'])->middleware('throttle:10,1');
        Route::get('print-jobs', [PrinterController::class, 'jobs']);
        Route::get('scans', [ScanController::class, 'index']);
        Route::post('scans', [ScanController::class, 'store']);
        Route::post('scans/fetch', [ScanController::class, 'fetch'])->middleware('throttle:10,1');
        Route::get('scans/{scan}', [ScanController::class, 'show']);
        Route::patch('scans/{scan}', [ScanController::class, 'update']);
        Route::get('scans/{scan}/file', [ScanController::class, 'file']);
        Route::post('scans/{scan}/attach', [ScanController::class, 'attach']);
        Route::post('scans/{scan}/ignore', [ScanController::class, 'ignore']);
        Route::delete('scans/{scan}', [ScanController::class, 'destroy']);

        // Tâches et planning
        Route::get('tasks/summary', [TaskController::class, 'summary'])->name('tasks.summary');
        Route::apiResource('tasks', TaskController::class);
        Route::post('tasks/{task}/subtasks', [TaskController::class, 'addSubtask']);
        Route::patch('subtasks/{subtask}', [TaskController::class, 'updateSubtask']);
        Route::delete('subtasks/{subtask}', [TaskController::class, 'removeSubtask']);

        // Comptabilité : dépenses, caisses, catégories, transactions, bilan
        Route::get('expenses/summary', [ExpenseController::class, 'summary'])->name('expenses.summary');
        Route::apiResource('expenses', ExpenseController::class);
        Route::post('expenses/{expense}/receipt', [ExpenseController::class, 'receipt']);
        Route::post('expenses/{expense}/approve', [ExpenseController::class, 'approve']);
        Route::post('expenses/{expense}/reject', [ExpenseController::class, 'reject']);
        Route::post('expenses/{expense}/reimburse', [ExpenseController::class, 'reimburse']);
        Route::apiResource('expense-categories', ExpenseCategoryController::class)->except('show')->parameters(['expense-categories' => 'category']);
        Route::apiResource('expense-spaces', ExpenseSpaceController::class)->parameters(['expense-spaces' => 'space']);
        Route::post('expense-spaces/{space}/fundings', [ExpenseSpaceController::class, 'fund']);
        Route::delete('expense-space-fundings/{funding}', [ExpenseSpaceController::class, 'removeFunding']);
        Route::apiResource('transactions', TransactionController::class)->except('show');
        Route::get('accounting/summary', [AccountingController::class, 'summary']);
        Route::get('accounting/ledger', [AccountingController::class, 'ledger']);

        // Notes, liens et documents de toute fiche : clients, projets (voir App\Support\Attachable)
        Route::where(['type' => implode('|', array_keys(Attachable::TYPES)), 'id' => '[0-9]+'])->group(function () {
            Route::get('{type}/{id}/notes', [NoteController::class, 'index']);
            Route::post('{type}/{id}/notes', [NoteController::class, 'store']);
            Route::get('{type}/{id}/links', [LinkController::class, 'index']);
            Route::post('{type}/{id}/links', [LinkController::class, 'store']);
            Route::get('{type}/{id}/documents', [DocumentController::class, 'index']);
            Route::post('{type}/{id}/documents', [DocumentController::class, 'store']);
        });
        Route::where(['type' => implode('|', Attachable::COMMENTABLE), 'id' => '[0-9]+'])->group(function () {
            Route::get('{type}/{id}/comments', [CommentController::class, 'index']);
            Route::post('{type}/{id}/comments', [CommentController::class, 'store'])->middleware('throttle:60,1');
            Route::get('{type}/{id}/mentionable', [CommentController::class, 'mentionable']);
        });
        // Contacts liés à un projet ou à un devis (rôle sur la fiche)
        Route::where(['type' => 'projects|quotes', 'id' => '[0-9]+'])->group(function () {
            Route::get('{type}/{id}/contacts', [\App\Http\Controllers\Api\V1\RecordContactController::class, 'index']);
            Route::post('{type}/{id}/contacts', [\App\Http\Controllers\Api\V1\RecordContactController::class, 'store']);
            Route::post('{type}/{id}/contacts/order', [\App\Http\Controllers\Api\V1\RecordContactController::class, 'reorder']);
        });
        // Lectures groupées pour la copie hors ligne du mobile (une page au lieu d'un appel par fiche)
        Route::get('comments/all', [CommentController::class, 'all']);
        Route::get('record-contacts/all', [\App\Http\Controllers\Api\V1\RecordContactController::class, 'all']);
        Route::patch('record-contacts/{recordContact}', [\App\Http\Controllers\Api\V1\RecordContactController::class, 'update']);
        Route::delete('record-contacts/{recordContact}', [\App\Http\Controllers\Api\V1\RecordContactController::class, 'destroy']);
        Route::patch('comments/{comment}', [CommentController::class, 'update']);
        Route::delete('comments/{comment}', [CommentController::class, 'destroy']);
        Route::patch('notes/{note}', [NoteController::class, 'update']);
        Route::delete('notes/{note}', [NoteController::class, 'destroy']);
        Route::patch('links/{link}', [LinkController::class, 'update']);
        Route::delete('links/{link}', [LinkController::class, 'destroy']);
        Route::get('documents/{document}/download', [DocumentController::class, 'download'])->name('documents.download');
        Route::delete('documents/{document}', [DocumentController::class, 'destroy']);

        // Entreprise, banque, signature et paramètres
        Route::get('company', [CompanyController::class, 'show']);
        Route::patch('company', [CompanyController::class, 'update']);
        Route::post('company/logo', [CompanyController::class, 'storeLogo']);
        Route::delete('company/logo', [CompanyController::class, 'destroyLogo']);
        Route::get('company/{kind}', [CompanyController::class, 'showImage'])->whereIn('kind', ['signature', 'stamp']);
        Route::post('company/{kind}', [CompanyController::class, 'storeImage'])->whereIn('kind', ['signature', 'stamp']);
        Route::delete('company/{kind}', [CompanyController::class, 'destroyImage'])->whereIn('kind', ['signature', 'stamp']);
        Route::apiResource('bank-accounts', BankAccountController::class)->except('show')
            ->parameters(['bank-accounts' => 'bankAccount']);
        Route::get('settings', [SettingsController::class, 'show']);
        Route::patch('settings', [SettingsController::class, 'update']);
        Route::get('settings/numbering-preview', [SettingsController::class, 'numberingPreview']);

        Route::get('email-signatures', [EmailSignatureController::class, 'index']);
        Route::post('email-signatures', [EmailSignatureController::class, 'store']);
        Route::patch('email-signatures/{signature}', [EmailSignatureController::class, 'update']);
        Route::delete('email-signatures/{signature}', [EmailSignatureController::class, 'destroy']);
        Route::post('email-signatures/{signature}/image', [EmailSignatureController::class, 'storeImage']);
        Route::delete('email-signatures/{signature}/image', [EmailSignatureController::class, 'destroyImage']);

        Route::get('assignees', AssigneeController::class)->name('assignees');

        Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
        Route::post('notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.read-all');
        Route::post('notifications/{id}/read', [NotificationController::class, 'read'])->name('notifications.read');
    });
});
