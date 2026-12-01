<?php

use App\Models\Badge;
use App\Models\BadgeHolder;
use App\Models\BadgeTemplate;
use App\Models\Client;
use App\Models\Project;
use App\Support\BadgeLayout;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    Storage::fake('public');
    Storage::fake('local');
    $this->client = Client::factory()->create(['name' => 'CBAO']);
});

/** Nombre de pages d'un PDF. */
function pdfPages(string $pdf): int
{
    return preg_match_all('#/Type\s*/Page[^s]#', $pdf);
}

function freeLayout(): array
{
    return [
        ['id' => 'band', 'type' => 'shape', 'x' => 0, 'y' => 0, 'w' => 85.6, 'h' => 10.04, 'background' => '#0f766e'],
        ['id' => 'name', 'type' => 'field', 'field' => 'full_name', 'x' => 30, 'y' => 14, 'w' => 52, 'h' => 6, 'font_size' => 10, 'bold' => true, 'ignored' => 'x'],
        ['id' => 'num', 'type' => 'field', 'field' => 'number', 'label' => 'N°', 'x' => 30, 'y' => 22, 'w' => 30, 'h' => 6],
        ['id' => 'photo', 'type' => 'photo', 'x' => 3, 'y' => 13, 'w' => 24, 'h' => 32],
    ];
}

it('dessine un modèle en placement libre, recto verso, réservé à badges.templates', function () {
    Sanctum::actingAs(userWithRole('project_manager'));
    $this->postJson('/api/v1/badge-templates', ['name' => 'Chantier'])->assertForbidden();

    Sanctum::actingAs(userWithRole('admin'));
    $t = $this->postJson('/api/v1/badge-templates', [
        'name' => 'Chantier CBAO', 'client_id' => $this->client->id, 'has_back' => true, 'number_format' => 'CBAO-{####}', 'default_validity_months' => 6,
        'front_layout' => freeLayout(),
        'back_layout' => [['id' => 'rules', 'type' => 'text', 'text' => "Badge personnel.\nÀ rendre en fin de mission.", 'x' => 5, 'y' => 5, 'w' => 75, 'h' => 20]],
    ])->assertCreated()
        ->assertJsonPath('data.has_custom_layout', true)
        ->assertJsonPath('data.next_number_preview', 'CBAO-0001')
        ->assertJsonPath('data.width_mm', 85.6)
        ->json('data');
    // Stockée propre : clés inconnues retirées, au dixième de mm
    expect($t['front_layout'][0]['h'])->toEqual(10)->and($t['front_layout'][1])->not->toHaveKey('ignored');

    $this->patchJson("/api/v1/badge-templates/{$t['id']}", ['front_layout' => [['id' => 'x', 'type' => 'video', 'x' => 0, 'y' => 0, 'w' => 5, 'h' => 5]]])
        ->assertStatus(422)->assertJsonValidationErrors('front_layout.0.type');
    $this->patchJson("/api/v1/badge-templates/{$t['id']}", ['front_layout' => [['id' => 'x', 'type' => 'field', 'x' => 0, 'y' => 0, 'w' => 5, 'h' => 5]]])
        ->assertStatus(422)->assertJsonValidationErrors('front_layout.0.field');

    // Un ancien modèle sans mise en page garde ses réglages (bandeau, titre, champs cochés)
    $old = BadgeTemplate::create(['name' => 'Ancien', 'title' => 'ARP', 'fields' => ['job_title']]);
    $front = $this->getJson("/api/v1/badge-templates/{$old->id}")->assertJsonPath('data.has_custom_layout', false)->json('data.front_layout');
    expect(collect($front)->pluck('id')->all())->toContain('band', 'title', 'photo', 'name', 'f-job_title');

    $copy = $this->postJson("/api/v1/badge-templates/{$t['id']}/duplicate")->assertCreated()->json('data');
    expect($copy['name'])->toBe('Chantier CBAO (copie)')->and($copy['front_layout'])->toEqual($t['front_layout']);

    Sanctum::actingAs(userWithRole('sales'));
    $this->getJson('/api/v1/badge-templates')->assertOk()->assertJsonCount(3, 'data');
    $this->postJson('/api/v1/badge-holders', ['lastname' => 'Diop'])->assertForbidden();
});

it('affecte un modèle à une liste de personnes : numéros à la suite, sans doublon ni personne partie', function () {
    Sanctum::actingAs(userWithRole('admin'));
    $t = BadgeTemplate::create(['name' => 'Chantier', 'number_format' => 'CBAO-{####}', 'default_validity_months' => 6, 'client_id' => $this->client->id]);
    $people = collect(['Awa', 'Moussa', 'Fatou'])->map(fn ($n) => BadgeHolder::create(['firstname' => $n, 'lastname' => 'Diop']));
    $gone = BadgeHolder::create(['lastname' => 'Ba', 'status' => 'left']);

    $r = $this->postJson("/api/v1/badge-templates/{$t->id}/assign", ['holder_ids' => [...$people->pluck('id'), $gone->id]])->assertCreated();
    expect(collect($r->json('data'))->pluck('number')->all())->toBe(['CBAO-0001', 'CBAO-0002', 'CBAO-0003'])
        ->and($r->json('data.0.status.value'))->toBe('to_print')
        ->and($r->json('data.0.valid_until'))->toBe(now()->addMonths(6)->toDateString())
        ->and($r->json('data.0.client_id'))->toBe($this->client->id)
        ->and($r->json('skipped.0.reason'))->toBe('est partie');

    // Deux badges actifs du même modèle : refusé ; d'un autre modèle : accepté
    $again = $this->postJson("/api/v1/badge-templates/{$t->id}/assign", ['holder_ids' => [$people[0]->id]])->assertCreated();
    expect($again->json('data'))->toBe([])->and($again->json('skipped.0.reason'))->toBe('a déjà un badge en cours de ce modèle');
    $other = BadgeTemplate::create(['name' => 'Visiteur']);
    $this->postJson("/api/v1/badge-templates/{$other->id}/assign", ['holder_ids' => [$people[0]->id]])->assertCreated()->assertJsonCount(1, 'data');

    // 50 personnes d'un coup, numéros sans doublon
    $many = collect(range(1, 50))->map(fn ($i) => BadgeHolder::create(['lastname' => "P{$i}"])->id);
    $this->postJson("/api/v1/badge-templates/{$t->id}/assign", ['holder_ids' => $many->all()])->assertCreated()->assertJsonCount(50, 'data');
    expect(Badge::where('badge_template_id', $t->id)->distinct()->count('number'))->toBe(53)
        ->and($t->refresh()->next_number)->toBe(54);

    $this->getJson("/api/v1/badges?template_id={$t->id}&status=to_print&per_page=10")->assertOk()
        ->assertJsonPath('meta.total', 53)->assertJsonPath('meta.counts.to_print', 53)->assertJsonCount(10, 'data');
    $this->getJson("/api/v1/badge-holders?without_template_id={$t->id}")->assertOk()->assertJsonPath('meta.total', 0);
    $this->getJson("/api/v1/badge-templates/{$t->id}")->assertJsonPath('data.active_badges_count', 53)->assertJsonPath('data.to_print_count', 53);
});

it('importe une liste collée depuis un tableur : doublons signalés, mise à jour au choix, affectation directe', function () {
    Sanctum::actingAs(userWithRole('project_manager'));
    BadgeHolder::create(['firstname' => 'Awa', 'lastname' => 'Ndiaye', 'employee_number' => 'M-1', 'client_id' => $this->client->id]);
    $t = BadgeTemplate::create(['name' => 'Chantier', 'number_format' => 'B-{###}']);

    $r = $this->postJson('/api/v1/badge-holders/import', ['client_id' => $this->client->id, 'template_id' => $t->id, 'rows' => [
        ['firstname' => 'Awa', 'lastname' => 'NDIAYE', 'employee_number' => 'M-1', 'job_title' => 'Cheffe'],
        ['firstname' => 'Moussa', 'lastname' => 'Diop', 'employee_number' => 'M-2', 'extra_1' => 'Équipe A'],
        ['firstname' => 'Fatou', 'lastname' => 'Sall'],
    ]])->assertCreated();
    expect($r->json('data'))->toMatchArray(['created' => 2, 'updated' => 0, 'assigned' => 2])
        ->and($r->json('data.skipped.0'))->toMatchArray(['row' => 1, 'name' => 'Awa NDIAYE']);
    expect(BadgeHolder::where('employee_number', 'M-2')->value('extra_1'))->toBe('Équipe A');

    $this->postJson('/api/v1/badge-holders/import', ['client_id' => $this->client->id, 'on_duplicate' => 'update', 'rows' => [
        ['lastname' => 'Ndiaye', 'firstname' => 'Awa', 'employee_number' => 'M-1', 'job_title' => 'Cheffe de chantier'],
    ]])->assertCreated()->assertJsonPath('data.updated', 1);
    expect(BadgeHolder::where('employee_number', 'M-1')->value('job_title'))->toBe('Cheffe de chantier');

    $this->postJson('/api/v1/badge-holders/import', ['rows' => [['firstname' => 'Sans nom']]])
        ->assertStatus(422)->assertJsonPath('errors', fn ($e) => str_contains(json_encode($e, JSON_UNESCAPED_UNICODE), 'Ligne 1 : le nom est obligatoire.'));

    // Photos en lot, nommées par matricule ou par nom ; recadrées en 600 × 800
    $r = $this->post('/api/v1/badge-holders/photos', ['files' => [
        UploadedFile::fake()->image('M-2.jpg', 1200, 800),
        UploadedFile::fake()->image('Fatou Sall.png', 300, 400),
        UploadedFile::fake()->image('inconnu.jpg', 300, 400),
    ]], ['Accept' => 'application/json'])->assertOk();
    expect(collect($r->json('data.matched'))->pluck('name')->all())->toBe(['Moussa Diop', 'Fatou Sall'])
        ->and($r->json('data.unmatched'))->toBe(['inconnu.jpg']);
    $photo = BadgeHolder::where('employee_number', 'M-2')->value('photo_path');
    expect(getimagesizefromstring(Storage::disk('public')->get($photo))[0])->toBe(600)
        ->and(getimagesizefromstring(Storage::disk('public')->get($photo))[1])->toBe(800);
});

it('suit les états avec leur historique, remplace un badge perdu et fait expirer les badges passés', function () {
    $admin = userWithRole('admin');
    Sanctum::actingAs($admin);
    $t = BadgeTemplate::create(['name' => 'Chantier', 'number_format' => 'C-{##}']);
    $h = BadgeHolder::create(['lastname' => 'Diop']);
    $id = $this->postJson("/api/v1/badge-templates/{$t->id}/assign", ['holder_ids' => [$h->id]])->json('data.0.id');

    $this->postJson('/api/v1/badges/status', ['ids' => [$id], 'status' => 'printed'])->assertOk()->assertJsonPath('data.0.printed_at', fn ($v) => $v !== null);
    $this->postJson('/api/v1/badges/status', ['ids' => [$id], 'status' => 'given', 'note' => 'Remis à l\'accueil'])->assertOk();
    $events = $this->getJson("/api/v1/badges/{$id}")->json('data.events');
    expect(collect($events)->pluck('status.value')->all())->toBe(['given', 'printed', 'to_print'])
        ->and($events[0]['note'])->toBe('Remis à l\'accueil')->and($events[0]['creator']['id'])->toBe($admin->id);

    $new = $this->postJson("/api/v1/badges/{$id}/replace", ['note' => 'Perdu sur le chantier'])->assertCreated()->json('data');
    expect($new['number'])->toBe('C-02')->and($new['status']['value'])->toBe('to_print');
    expect(Badge::find($id)->status)->toBe('lost');
    // L'ancien ne revient pas en circulation tant que le nouveau l'est
    $this->postJson('/api/v1/badges/status', ['ids' => [$id], 'status' => 'given'])->assertStatus(422);
    // Numéro unique dans le modèle
    $this->patchJson("/api/v1/badges/{$new['id']}", ['number' => 'C-01'])->assertStatus(422)->assertJsonValidationErrors('number');

    Badge::find($new['id'])->forceFill(['status' => 'given', 'valid_until' => now()->subDay()])->save();
    $this->artisan('badges:expire')->assertSuccessful();
    expect(Badge::find($new['id'])->status)->toBe('expired');

    // Une personne dont un badge a été imprimé ne se supprime pas
    $this->deleteJson("/api/v1/badge-holders/{$h->id}")->assertStatus(422);
    $this->patchJson("/api/v1/badge-holders/{$h->id}", ['status' => 'left'])->assertOk()->assertJsonPath('data.left_at', now()->toDateString());
});

it('imprime en cartes CR80 recto puis verso, en planches A4 avec versos, et la liste de remise', function () {
    Sanctum::actingAs(userWithRole('admin'));
    $t = BadgeTemplate::create(['name' => 'Chantier', 'has_back' => true, 'front_layout' => freeLayout(),
        'back_layout' => [['id' => 'r', 'type' => 'text', 'text' => 'Règles', 'x' => 5, 'y' => 5, 'w' => 70, 'h' => 10]]]);
    $ids = collect(range(1, 12))->map(fn ($i) => BadgeHolder::create(['firstname' => 'P', 'lastname' => "N{$i}"])->id);
    $badges = collect($this->postJson("/api/v1/badge-templates/{$t->id}/assign", ['holder_ids' => $ids->all()])->json('data'))->pluck('id')->implode(',');

    $cards = $this->get("/api/v1/badges/pdf?ids={$badges}&format=card")->assertOk()->getContent();
    expect(substr($cards, 0, 4))->toBe('%PDF')->and(pdfPages($cards))->toBe(24);
    // 12 cartes : planche de 10 + planche de 2, chacune suivie de ses versos
    $a4 = $this->get("/api/v1/badges/pdf?ids={$badges}&format=a4")->assertOk()->getContent();
    expect(pdfPages($a4))->toBe(4);
    expect(substr($this->get("/api/v1/badges/pdf?ids={$badges}&format=handover")->assertOk()->getContent(), 0, 4))->toBe('%PDF');
    // Le PDF ne change pas l'état : c'est l'appli qui le demande ensuite
    expect(Badge::where('status', 'to_print')->count())->toBe(12);
    expect(substr($this->get("/api/v1/badge-templates/{$t->id}/preview")->assertOk()->getContent(), 0, 4))->toBe('%PDF');

    // Chaque élément est placé au mm ; un champ vide n'imprime rien, pas même son libellé
    $html = view('pdf.partials.badge_face', ['w' => 85.6, 'h' => 54, 'bg' => null, 'elements' => [
        ['type' => 'field', 'x' => 30, 'y' => 14, 'w' => 52, 'h' => 6, 'value' => 'Awa NDIAYE', 'src' => null, 'bold' => true],
        ['type' => 'field', 'x' => 30, 'y' => 22, 'w' => 52, 'h' => 6, 'value' => '', 'label' => 'Matricule', 'src' => null],
    ]])->render();
    expect($html)->toContain('left:30mm; top:14mm; width:52mm')->toContain('Awa NDIAYE')->toContain('font-weight:bold')->not->toContain('Matricule');
    expect(BadgeLayout::formatNumber('CBAO-{YYYY}-{###}', 7, new DateTime('2026-11-30')))->toBe('CBAO-2026-007')
        ->and(BadgeLayout::formatNumber('V-', 12))->toBe('V-12');
});

it('montre au chef de projet les badges de ses projets et ceux sans projet, pas les autres', function () {
    $pm = userWithRole('project_manager');
    $mine = Project::factory()->create(['manager_id' => $pm->id]);
    $other = Project::factory()->create();
    $t = BadgeTemplate::create(['name' => 'Chantier']);
    $make = fn (?Project $p, string $name) => Badge::create(['badge_holder_id' => BadgeHolder::create(['lastname' => $name])->id, 'badge_template_id' => $t->id, 'project_id' => $p?->id]);
    $a = $make($mine, 'A');
    $make(null, 'B');
    $c = $make($other, 'C');

    Sanctum::actingAs($pm);
    expect(collect($this->getJson('/api/v1/badges')->assertOk()->json('data'))->pluck('lastname')->all())->toBe(['A', 'B']);
    $this->getJson("/api/v1/badges/{$c->id}")->assertForbidden();
    $this->patchJson("/api/v1/badges/{$a->id}", ['valid_until' => '2027-06-30'])->assertOk();
    $this->postJson("/api/v1/badge-templates/{$t->id}/assign", ['holder_ids' => [BadgeHolder::create(['lastname' => 'D'])->id], 'project_id' => $other->id])->assertForbidden();

    Sanctum::actingAs(userWithRole('technician'));
    $this->getJson('/api/v1/badges')->assertForbidden();
    $this->getJson('/api/v1/badge-holders')->assertForbidden();
});

it('reprend les badges des projets : chaque badge retrouve sa personne, avec sa photo et son modèle', function () {
    $project = Project::factory()->create(['client_id' => $this->client->id]);
    $t = BadgeTemplate::create(['name' => 'Ancien']);
    $row = fn (array $v) => DB::table('badges')->insertGetId([...$v, 'project_id' => $project->id, 'badge_template_id' => $t->id, 'status' => 'to_print', 'created_at' => now(), 'updated_at' => now()]);
    $a = $row(['firstname' => 'Awa', 'lastname' => 'Ndiaye', 'employee_number' => 'M-1', 'photo_path' => 'badges/photos/awa.jpg', 'printed_at' => now()]);
    $b = $row(['firstname' => 'Awa', 'lastname' => 'Ndiaye', 'employee_number' => 'M-1']);
    $c = $row(['firstname' => 'Moussa', 'lastname' => 'Diop']);

    $migration = require database_path('migrations/2026_11_30_000002_create_badge_holders_and_layouts.php');
    (new ReflectionMethod($migration, 'moveExistingBadges'))->invoke($migration);

    $badges = Badge::with('holder')->whereKey([$a, $b, $c])->get()->keyBy('id');
    expect($badges[$a]->badge_holder_id)->toBe($badges[$b]->badge_holder_id)
        ->and($badges[$a]->holder->photo_path)->toBe('badges/photos/awa.jpg')
        ->and($badges[$a]->holder->client_id)->toBe($this->client->id)
        ->and($badges[$a]->status)->toBe('printed')->and($badges[$b]->status)->toBe('to_print')
        ->and($badges[$c]->holder->fullName())->toBe('Moussa Diop')
        ->and($badges[$c]->badge_template_id)->toBe($t->id);
});

it('fusionne un doublon : ses badges passent sur la fiche, les champs vides se complètent, sauf conflit de modèle', function () {
    Sanctum::actingAs(userWithRole('project_manager'));
    $a = BadgeTemplate::create(['name' => 'Chantier']);
    $b = BadgeTemplate::create(['name' => 'Visiteur']);
    $keep = BadgeHolder::create(['firstname' => 'Awa', 'lastname' => 'Ndiaye', 'job_title' => 'Cheffe', 'notes' => 'Fiche 1']);
    $dup = BadgeHolder::create(['firstname' => 'Awa', 'lastname' => 'NDIAYE', 'job_title' => 'Autre', 'employee_number' => 'M-9', 'phone' => '77 1', 'notes' => 'Fiche 2']);
    Badge::create(['badge_holder_id' => $keep->id, 'badge_template_id' => $a->id]);
    $moved = Badge::create(['badge_holder_id' => $dup->id, 'badge_template_id' => $b->id]);

    $this->postJson("/api/v1/badge-holders/{$keep->id}/merge", ['from_id' => $keep->id])->assertStatus(422);
    $this->postJson("/api/v1/badge-holders/{$keep->id}/merge", ['from_id' => $dup->id])->assertOk()
        ->assertJsonPath('data.job_title', 'Cheffe')->assertJsonPath('data.employee_number', 'M-9')->assertJsonPath('data.phone', '77 1')
        ->assertJsonPath('data.notes', "Fiche 1\nFiche 2")->assertJsonPath('data.active_badges_count', 2);
    expect($moved->refresh()->badge_holder_id)->toBe($keep->id)->and(BadgeHolder::find($dup->id))->toBeNull()
        ->and($moved->events()->first()->note)->toBe('Fiche fusionnée avec celle de Awa Ndiaye');

    // Deux badges en cours du même modèle : on ne fusionne pas
    $other = BadgeHolder::create(['lastname' => 'Ndiaye']);
    Badge::create(['badge_holder_id' => $other->id, 'badge_template_id' => $a->id]);
    $this->postJson("/api/v1/badge-holders/{$keep->id}/merge", ['from_id' => $other->id])->assertStatus(422)
        ->assertJsonPath('message', fn ($m) => str_contains($m, '« Chantier »'));
});

it('prévient 30 jours avant l\'expiration, une fois par badge, ceux qui voient le badge', function () {
    $admin = userWithRole('admin');
    $pm = userWithRole('project_manager');
    $other = Project::factory()->create();
    $t = BadgeTemplate::create(['name' => 'Chantier']);
    $make = fn (string $name, int $days, string $status = 'given', ?Project $p = null) => tap(
        Badge::create(['badge_holder_id' => BadgeHolder::create(['firstname' => 'P', 'lastname' => $name])->id, 'badge_template_id' => $t->id, 'project_id' => $p?->id, 'valid_until' => today()->addDays($days)]),
        fn ($b) => $b->forceFill(['status' => $status])->save(),
    );
    $make('Diop', 20);
    $make('Sall', 5, 'printed');
    $make('Ba', 60);
    $make('Fall', 10, 'returned');
    $make('Kane', 15, 'given', $other);

    $this->artisan('badges:expire')->assertSuccessful();
    $n = $admin->notifications()->first()->data;
    expect($admin->notifications()->count())->toBe(1)->and($n['kind'])->toBe('badge.expiring')->and($n['badge_template_id'])->toBe($t->id)
        ->and($n['title'])->toBe('3 badges « Chantier » expirent bientôt')
        ->and($n['body'])->toContain('P Sall, P Kane, P Diop')->not->toContain('P Ba');
    // Le chef de projet ne voit pas le badge du projet d'un autre
    expect($pm->notifications()->first()->data['title'])->toBe('2 badges « Chantier » expirent bientôt');

    $this->artisan('badges:expire')->assertSuccessful();
    expect($admin->notifications()->count())->toBe(1);
    // Nouvelle date : nouvelle alerte le moment venu
    Sanctum::actingAs($admin);
    $diop = Badge::whereHas('holder', fn ($h) => $h->where('lastname', 'Diop'))->first();
    $this->patchJson("/api/v1/badges/{$diop->id}", ['valid_until' => today()->addDays(25)->toDateString()])->assertOk();
    expect($diop->refresh()->expiry_notified_at)->toBeNull();
});

it('liste les badges à récupérer : imprimés ou remis à une personne partie', function () {
    Sanctum::actingAs(userWithRole('admin'));
    $t = BadgeTemplate::create(['name' => 'Chantier']);
    $gone = BadgeHolder::create(['lastname' => 'Partie', 'status' => 'left']);
    $here = BadgeHolder::create(['lastname' => 'Là']);
    $given = Badge::create(['badge_holder_id' => $gone->id, 'badge_template_id' => $t->id]);
    $given->forceFill(['status' => 'given'])->save();
    Badge::create(['badge_holder_id' => $gone->id, 'badge_template_id' => $t->id])->forceFill(['status' => 'returned'])->save();
    Badge::create(['badge_holder_id' => $here->id, 'badge_template_id' => $t->id])->forceFill(['status' => 'given'])->save();

    $this->getJson("/api/v1/badges?template_id={$t->id}&status=to_collect")->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $given->id)->assertJsonPath('meta.counts.to_collect', 1);
});
