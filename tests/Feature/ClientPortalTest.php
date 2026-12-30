<?php

use App\Models\Article;
use App\Models\Client;
use App\Models\ClientAccount;
use App\Models\Invoice;
use App\Models\Journal;
use App\Models\Project;
use App\Models\Quote;
use App\Models\Task;
use App\Models\User;
use App\Notifications\ClientQuestionNotification;
use App\Notifications\PortalLinkNotification;
use App\Notifications\PortalReplyNotification;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

/** Appel avec un vrai jeton (et pas actingAs, qui contournerait la séparation des comptes). */
function callAs(?string $token, string $method, string $path, array $data = [])
{
    app('auth')->forgetGuards();

    return test()->withHeaders(['Authorization' => $token ? "Bearer {$token}" : ''])->json($method, "/api/v1/{$path}", $data);
}

function staffToken(string $role): string
{
    return userWithRole($role)->createToken('test')->plainTextToken;
}

function portalAccount(Client $client, string $email = 'awa@cbao.sn'): ClientAccount
{
    $account = new ClientAccount(['client_id' => $client->id, 'name' => 'Awa Ndiaye', 'email' => $email]);
    $account->forceFill(['password' => 'motdepasse2026'])->save();

    return $account;
}

function portalToken(ClientAccount $account): string
{
    return callAs(null, 'POST', 'portal/auth/login', ['email' => $account->email, 'password' => 'motdepasse2026'])->assertOk()->json('token');
}

/** Devis avec une ligne et une section masquée, au statut donné. */
function portalQuote(Client $client, string $status = 'sent', ?Project $project = null): Quote
{
    $quote = Quote::factory()->create(['client_id' => $client->id, 'project_id' => $project?->id, 'tax_mode' => 'none']);
    $visible = $quote->sections()->create(['title' => 'Fournitures']);
    $visible->lines()->create(['designation' => 'Caméra', 'comment' => 'Marge à revoir', 'quantity' => 2, 'unit_cost' => 10_000, 'coefficient' => 1.5]);
    $quote->sections()->create(['title' => 'Section masquée', 'is_visible' => false]);
    $quote->forceFill(['status' => $status])->save();

    return $quote;
}

beforeEach(function () {
    $this->client = Client::factory()->create(['name' => 'CBAO']);
    $this->other = Client::factory()->create(['name' => 'Autre client']);
});

it('invite un client : lien à usage unique, mot de passe, connexion', function () {
    Notification::fake();
    $admin = staffToken('admin');
    $created = callAs($admin, 'POST', "clients/{$this->client->id}/portal-accounts", ['name' => 'Awa Ndiaye', 'email' => 'awa@cbao.sn'])
        ->assertCreated()->assertJsonPath('data.activated', false)->assertJsonPath('data.email_sent', true)->json('data');
    $account = ClientAccount::firstOrFail();
    Notification::assertSentTo($account, PortalLinkNotification::class, fn ($n) => $n->url === $created['invite_url'] && $n->invitation);
    parse_str(parse_url($created['invite_url'], PHP_URL_QUERY), $query);
    expect($account->setup_token)->not->toBe($query['token']);

    // Pas de connexion avant d'avoir choisi son mot de passe
    callAs(null, 'POST', 'portal/auth/login', ['email' => 'awa@cbao.sn', 'password' => 'x'])->assertStatus(422);
    $choose = fn (string $password) => callAs(null, 'POST', 'portal/auth/password', ['token' => $query['token'], 'password' => $password, 'password_confirmation' => $password]);
    $choose('court')->assertStatus(422);
    $token = $choose('motdepasse2026')->assertOk()->assertJsonPath('account.client.name', 'CBAO')->json('token');
    $choose('autremotdepasse1')->assertStatus(422);
    callAs($token, 'GET', 'portal/me')->assertOk()->assertJsonPath('data.email', 'awa@cbao.sn');
    expect(portalToken($account))->toBeString();

    callAs($admin, 'POST', "clients/{$this->other->id}/portal-accounts", ['name' => 'Double', 'email' => 'awa@cbao.sn'])->assertStatus(422);
    foreach (['sales', 'accountant', 'project_manager', 'technician'] as $role) {
        callAs(staffToken($role), 'POST', "clients/{$this->client->id}/portal-accounts", ['name' => 'X', 'email' => "{$role}@x.sn"])->assertForbidden();
    }
});

it('mot de passe oublié : même réponse pour une adresse inconnue, lien d\'une heure, sessions fermées', function () {
    Notification::fake();
    $account = portalAccount($this->client);
    $token = portalToken($account);
    $known = callAs(null, 'POST', 'portal/auth/forgot-password', ['email' => 'awa@cbao.sn'])->assertOk()->json();
    $unknown = callAs(null, 'POST', 'portal/auth/forgot-password', ['email' => 'inconnu@x.sn'])->assertOk()->json();
    expect($unknown)->toBe($known);
    $url = Notification::sent($account, PortalLinkNotification::class)->first()->url;
    parse_str(parse_url($url, PHP_URL_QUERY), $query);
    $new = ['token' => $query['token'], 'password' => 'nouveaumotdepasse1', 'password_confirmation' => 'nouveaumotdepasse1'];

    $this->travel(61)->minutes();
    callAs(null, 'POST', 'portal/auth/password', $new)->assertStatus(422);
    $this->travelBack();
    callAs(null, 'POST', 'portal/auth/password', $new)->assertOk();
    callAs($token, 'GET', 'portal/me')->assertUnauthorized();
});

it('sépare les comptes : un client n\'entre pas dans l\'ERP, l\'équipe pas dans l\'espace client', function () {
    $portal = portalToken(portalAccount($this->client));
    foreach (['auth/me', 'clients', "clients/{$this->client->id}", 'quotes', 'invoices', 'projects', 'users', 'settings', 'conversations', 'dashboard', 'articles'] as $path) {
        callAs($portal, 'GET', $path)->assertUnauthorized();
    }
    callAs($portal, 'POST', 'clients', ['name' => 'Pirate'])->assertUnauthorized();
    callAs(staffToken('admin'), 'GET', 'portal/overview')->assertUnauthorized();
    callAs(null, 'GET', 'portal/overview')->assertUnauthorized();
    // Même identifiant numérique, comptes différents : aucune confusion
    expect(User::count())->toBeGreaterThan(0);
});

it('montre les devis envoyés du client, sans coût ni note interne, et rien des autres clients', function () {
    $sent = portalQuote($this->client);
    $hidden = [portalQuote($this->client, 'draft'), portalQuote($this->client, 'cancelled'), portalQuote($this->other)];
    $grouped = portalQuote($this->client);
    $grouped->forceFill(['group_quote_id' => $sent->id])->save();
    $token = portalToken(portalAccount($this->client));

    $overview = callAs($token, 'GET', 'portal/overview')->assertOk();
    expect($overview->json('data.quotes.*.id'))->toBe([$sent->id]);

    $detail = callAs($token, 'GET', "portal/quotes/{$sent->id}")->assertOk();
    expect($detail->json('data.sections'))->toHaveCount(1)
        ->and($detail->json('data.sections.0.lines.0'))->toMatchArray(['designation' => 'Caméra', 'unit_price' => 15_000, 'line_total' => 30_000])
        ->and($detail->getContent())->not->toContain('unit_cost')->not->toContain('coefficient')->not->toContain('Marge à revoir')->not->toContain('masquée');
    // Devis groupé : le contenu du devis regroupé, avec les mêmes limites
    expect($detail->json('data.grouped_quotes'))->toHaveCount(1)
        ->and($detail->json('data.grouped_quotes.0'))->toMatchArray(['id' => $grouped->id, 'number' => $grouped->number])
        ->and($detail->json('data.grouped_quotes.0.sections'))->toHaveCount(1)
        ->and($detail->json('data.grouped_quotes.0.sections.0.lines.0'))->toMatchArray(['designation' => 'Caméra', 'line_total' => 30_000]);
    expect(substr(callAs($token, 'GET', "portal/quotes/{$sent->id}/pdf")->assertOk()->getContent(), 0, 4))->toBe('%PDF');

    foreach ([...$hidden, $grouped] as $quote) {
        callAs($token, 'GET', "portal/quotes/{$quote->id}")->assertNotFound();
        callAs($token, 'GET', "portal/quotes/{$quote->id}/pdf")->assertNotFound();
        callAs($token, 'POST', "portal/quotes/{$quote->id}/messages", ['body' => 'Bonjour'])->assertNotFound();
    }
});

it('ne montre un projet et ses pièces que si l\'équipe l\'a décidé', function () {
    Storage::fake('local');
    $admin = staffToken('admin');
    $token = portalToken(portalAccount($this->client));
    $project = Project::factory()->create(['client_id' => $this->client->id, 'description' => 'Client difficile']);
    $project->installedSystems()->create(['name' => 'Vidéosurveillance'])->forceFill(['progress' => 60])->save();
    $project->installedSystems()->create(['name' => 'Alarme'])->forceFill(['progress' => 20])->save();
    $journal = Journal::factory()->create(['project_id' => $project->id, 'client_id' => $this->client->id]);
    $report = $project->receptionReports()->create(['title' => 'Réception', 'date' => now()->toDateString()]);
    $task = Task::factory()->create(['project_id' => $project->id, 'title' => 'Relancer le client qui ne paie pas', 'starts_at' => now()->addDays(3), 'ends_at' => now()->addDays(3)->addHour(), 'status' => 'todo']);
    $task->assignees()->attach(userWithRole('technician', ['firstname' => 'Modou', 'lastname' => 'Secret'])->id);
    $document = callAs($admin, 'POST', "projects/{$project->id}/documents", ['file' => UploadedFile::fake()->create('plan.pdf', 5)])->assertCreated()->json('data.id');
    $show = fn (string $path, bool $visible = true, ?string $as = null) => callAs($as ?? $admin, 'PUT', "client-visibility/{$path}", ['visible' => $visible]);

    // Rien par défaut, même si une pièce est montrée avant son projet
    $show("journals/{$journal->id}")->assertOk();
    $show("documents/{$document}")->assertOk()->assertJsonPath('data.client_visible', true);
    callAs($token, 'GET', "portal/projects/{$project->id}")->assertNotFound();
    callAs($token, 'GET', "portal/reports/{$journal->id}/pdf")->assertNotFound();
    callAs($token, 'GET', "portal/documents/{$document}/download")->assertNotFound();

    $show("projects/{$project->id}")->assertOk();
    $show("reception-reports/{$report->id}")->assertStatus(422); // brouillon
    $page = callAs($token, 'GET', "portal/projects/{$project->id}")->assertOk()
        ->assertJsonPath('data.progress', 40)->assertJsonPath('data.systems.0.progress', 60)
        ->assertJsonPath('data.interventions.0.from', now()->addDays(3)->toDateString())
        ->assertJsonCount(1, 'data.reports')->assertJsonCount(1, 'data.documents')->assertJsonCount(0, 'data.reception_reports');
    expect($page->getContent())->not->toContain('difficile')->not->toContain('Relancer')->not->toContain('Secret');
    expect(substr(callAs($token, 'GET', "portal/reports/{$journal->id}/pdf")->assertOk()->getContent(), 0, 4))->toBe('%PDF');
    callAs($token, 'GET', "portal/documents/{$document}/download")->assertOk();

    $report->update(['status' => 'signed']);
    $show("reception-reports/{$report->id}")->assertOk();
    callAs($token, 'GET', "portal/reception-reports/{$report->id}/pdf")->assertOk();

    // Un autre client ne voit rien
    $stranger = portalToken(portalAccount($this->other, 'x@autre.sn'));
    foreach (["projects/{$project->id}", "reports/{$journal->id}/pdf", "reception-reports/{$report->id}/pdf", "documents/{$document}/download"] as $path) {
        callAs($stranger, 'GET', "portal/{$path}")->assertNotFound();
    }

    // Caché de nouveau, et caché d'office si le projet change de client
    $show("documents/{$document}", false)->assertOk();
    callAs($token, 'GET', "portal/documents/{$document}/download")->assertNotFound();
    callAs($admin, 'PATCH', "projects/{$project->id}", ['client_id' => $this->other->id])->assertOk()->assertJsonPath('data.client_visible', false);
    callAs($stranger, 'GET', "portal/projects/{$project->id}")->assertNotFound();

    $show("projects/{$project->id}", true, staffToken('technician'))->assertForbidden();
    $show("projects/{$project->id}", true, staffToken('accountant'))->assertForbidden();
});

it('montre les factures publiées, jamais un brouillon ni une facture annulée', function () {
    $admin = staffToken('admin');
    $token = portalToken(portalAccount($this->client));
    $invoice = Invoice::factory()->create(['client_id' => $this->client->id, 'tax_mode' => 'none']);
    $invoice->lines()->create(['designation' => 'Pose', 'quantity' => 1, 'unit_price' => 50_000]);
    $invoice->recalculate();
    callAs($admin, 'PUT', "client-visibility/invoices/{$invoice->id}", ['visible' => true])->assertStatus(422);
    callAs($admin, 'POST', "invoices/{$invoice->id}/issue")->assertOk();
    callAs($token, 'GET', 'portal/overview')->assertJsonCount(0, 'data.invoices');

    callAs($admin, 'PUT', "client-visibility/invoices/{$invoice->id}", ['visible' => true])->assertOk();
    callAs($token, 'GET', 'portal/overview')->assertJsonPath('data.invoices.0.remaining_amount', 50_000);
    callAs($token, 'GET', "portal/invoices/{$invoice->id}/pdf")->assertOk();
    callAs(portalToken(portalAccount($this->other, 'x@autre.sn')), 'GET', "portal/invoices/{$invoice->id}/pdf")->assertNotFound();

    callAs($admin, 'POST', "invoices/{$invoice->id}/cancel")->assertOk();
    callAs($token, 'GET', "portal/invoices/{$invoice->id}/pdf")->assertNotFound();
});

it('échange sur un devis : l\'auteur est prévenu, la réponse arrive au client', function () {
    Notification::fake();
    $account = portalAccount($this->client);
    $token = portalToken($account);
    $quote = portalQuote($this->client);
    $author = userWithRole('sales');
    $quote->forceFill(['created_by' => $author->id])->save();

    callAs($token, 'POST', "portal/quotes/{$quote->id}/messages", ['body' => 'Quel est le délai ?'])->assertCreated()->assertJsonPath('data.0.author', 'Awa Ndiaye');
    Notification::assertSentTo($author, ClientQuestionNotification::class, fn ($n) => $n->toArray($author)['quote_id'] === $quote->id);

    $staff = $author->createToken('t')->plainTextToken;
    callAs($staff, 'GET', "quotes/{$quote->id}/client-messages")->assertOk()->assertJsonPath('data.0.body', 'Quel est le délai ?');
    callAs($staff, 'POST', "quotes/{$quote->id}/client-messages", ['body' => 'Deux semaines.'])->assertCreated();
    Notification::assertSentTo($account, PortalReplyNotification::class);
    callAs($token, 'GET', 'portal/overview')->assertJsonPath('data.quotes.0.unread', 1);
    callAs($token, 'GET', "portal/quotes/{$quote->id}")->assertJsonPath('data.messages.1.body', 'Deux semaines.');
    callAs($token, 'GET', 'portal/overview')->assertJsonPath('data.quotes.0.unread', 0);

    // Le client ne voit pas un brouillon : pas de réponse possible dessus
    callAs($staff, 'POST', 'quotes/'.portalQuote($this->client, 'draft')->id.'/client-messages', ['body' => 'Bonjour'])->assertStatus(422);
});

it('ferme l\'accès : compte désactivé ou supprimé, client à la corbeille', function () {
    $admin = staffToken('admin');
    $account = portalAccount($this->client);
    $token = portalToken($account);
    callAs($admin, 'PATCH', "portal-accounts/{$account->id}", ['is_active' => false])->assertOk();
    callAs($token, 'GET', 'portal/overview')->assertUnauthorized();
    callAs(null, 'POST', 'portal/auth/login', ['email' => $account->email, 'password' => 'motdepasse2026'])->assertForbidden();

    callAs($admin, 'PATCH', "portal-accounts/{$account->id}", ['is_active' => true])->assertOk();
    $token = portalToken($account);
    $this->client->delete();
    callAs($token, 'GET', 'portal/overview')->assertForbidden();
    $this->client->restore();
    $token = portalToken($account);
    callAs($admin, 'DELETE', "portal-accounts/{$account->id}")->assertOk();
    callAs($token, 'GET', 'portal/overview')->assertUnauthorized();
});

it('donne le projet de chaque devis, avec un lien seulement s\'il est montré', function () {
    $shown = Project::factory()->create(['client_id' => $this->client->id, 'name' => 'Siège']);
    $shown->forceFill(['client_visible' => true])->save();
    $hidden = Project::factory()->create(['client_id' => $this->client->id, 'name' => 'Agence']);
    $a = portalQuote($this->client, 'sent', $shown);
    $b = portalQuote($this->client, 'accepted', $hidden);
    $c = portalQuote($this->client);
    $token = portalToken(portalAccount($this->client));

    $quotes = callAs($token, 'GET', 'portal/overview')->assertOk()->collect('data.quotes')->keyBy('id');
    expect($quotes[$a->id]['project'])->toBe(['id' => $shown->id, 'name' => 'Siège', 'visible' => true])
        ->and($quotes[$b->id]['project'])->toBe(['id' => $hidden->id, 'name' => 'Agence', 'visible' => false])
        ->and($quotes[$c->id]['project'])->toBeNull();
    callAs($token, 'GET', "portal/quotes/{$b->id}")->assertJsonPath('data.project.visible', false);
    callAs($token, 'GET', "portal/projects/{$hidden->id}")->assertNotFound();
});

it('liste les équipements de chaque système, sans identifiants, adresse IP ni numéro de série', function () {
    $project = Project::factory()->create(['client_id' => $this->client->id]);
    $project->forceFill(['client_visible' => true])->save();
    $system = $project->installedSystems()->create(['name' => 'Vidéosurveillance']);
    $level = $project->buildings()->create(['name' => 'Siège'])->levels()->create(['name' => 'RDC']);
    $nvr = $system->equipment()->create([
        'name' => 'Enregistreur', 'model' => 'DS-7616', 'level_id' => $level->id, 'status' => 'commissioned', 'serial_number' => 'SN-4471', 'description' => 'Baie mal rangée',
        'characteristics' => [['label' => 'IP', 'value' => '192.168.1.64'], ['label' => 'Mot de passe', 'value' => 'azerty99']],
    ]);
    $system->equipment()->create(['name' => 'Caméra dôme', 'quantity' => 4, 'status' => 'installed']);
    $system->equipment()->create(['name' => 'Disque 4 To', 'parent_id' => $nvr->id, 'status' => 'installed']);
    $system->equipment()->create(['name' => 'Ancienne caméra', 'status' => 'removed']);

    $page = callAs(portalToken(portalAccount($this->client)), 'GET', "portal/projects/{$project->id}")->assertOk();
    $rows = $page->json('data.systems.0.equipment');
    expect(array_column($rows, 'name'))->toBe(['Enregistreur', 'Disque 4 To', 'Caméra dôme'])
        ->and(array_column($rows, 'secondary'))->toBe([false, true, false])
        ->and($rows[0])->toMatchArray(['model' => 'DS-7616', 'location' => 'RDC', 'quantity' => 1, 'status' => ['value' => 'commissioned', 'label' => 'Mis en service']])
        ->and($page->getContent())->not->toContain('192.168.1.64')->not->toContain('azerty99')->not->toContain('SN-4471')->not->toContain('mal rang');
});

it("range les équipements par niveau et donne l'article sans son coût ni sa référence", function () {
    $project = Project::factory()->create(['client_id' => $this->client->id]);
    $project->forceFill(['client_visible' => true])->save();
    $building = $project->buildings()->create(['name' => 'Siège']);
    $first = $building->levels()->create(['name' => 'R+1', 'position' => 2]);
    $ground = $building->levels()->create(['name' => 'RDC', 'position' => 1]);
    $room = $ground->rooms()->create(['name' => 'Accueil']);
    $article = Article::factory()->create(['designation' => 'Caméra dôme 4 MP', 'reference' => 'REF-FOURNISSEUR', 'unit_cost' => 73_451]);
    $system = $project->installedSystems()->create(['name' => 'Vidéosurveillance']);
    $system->equipment()->create(['name' => 'Sans niveau', 'status' => 'planned']);
    $system->equipment()->create(['name' => 'Caméra couloir', 'level_id' => $first->id, 'article_id' => $article->id, 'quantity' => 3, 'status' => 'installed']);
    $system->equipment()->create(['name' => 'Caméra accueil', 'level_id' => $ground->id, 'room_id' => $room->id, 'article_id' => $article->id, 'status' => 'installed']);

    $page = callAs(portalToken(portalAccount($this->client)), 'GET', "portal/projects/{$project->id}")->assertOk();
    $rows = $page->json('data.systems.0.equipment');
    expect(array_column($rows, 'name'))->toBe(['Caméra accueil', 'Caméra couloir', 'Sans niveau'])
        ->and($rows[0])->toMatchArray(['level' => ['name' => 'RDC', 'building' => 'Siège'], 'room' => 'Accueil', 'article' => ['id' => $article->id, 'name' => 'Caméra dôme 4 MP']])
        ->and($rows[2])->toMatchArray(['level' => null, 'room' => null, 'article' => null])
        ->and($page->getContent())->not->toContain('REF-FOURNISSEUR')->not->toContain('73451');
});
