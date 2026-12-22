<?php

use App\Models\Article;
use App\Models\Project;
use App\Models\Task;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

it('construit le chantier d\'un projet : bâtiments, niveaux, pièces, systèmes et équipements', function () {
    $pm = userWithRole('project_manager');
    $project = Project::factory()->create(['manager_id' => $pm->id]);
    $article = Article::factory()->create(['designation' => 'Caméra dôme 4 MP', 'unit_cost' => 50000]);

    Sanctum::actingAs($pm);
    $site = $this->postJson("/api/v1/projects/{$project->id}/buildings", ['name' => 'Bâtiment A'])->assertOk()->json('data');
    $buildingId = $site['buildings'][0]['id'];
    $site = $this->postJson("/api/v1/buildings/{$buildingId}/levels", ['name' => 'RDC'])->json('data');
    $levelId = $site['buildings'][0]['levels'][0]['id'];
    $site = $this->postJson("/api/v1/levels/{$levelId}/rooms", ['name' => 'Local technique'])->json('data');
    $roomId = $site['buildings'][0]['levels'][0]['rooms'][0]['id'];

    $site = $this->postJson("/api/v1/projects/{$project->id}/installed-systems", ['name' => 'Vidéosurveillance', 'building_id' => $buildingId])->assertOk()->json('data');
    $systemId = $site['systems'][0]['id'];
    $site = $this->postJson("/api/v1/installed-systems/{$systemId}/equipment", [
        'name' => 'Enregistreur 16 voies', 'type' => 'NVR', 'room_id' => $roomId, 'status' => 'installed',
        'characteristics' => [['label' => 'Adresse IP', 'value' => '192.168.1.10']],
    ])->assertCreated()->json('data');
    $nvr = $site['systems'][0]['equipment'][0];
    expect($nvr)->toMatchArray(['level_id' => $levelId, 'room_id' => $roomId])
        ->and($nvr['characteristics'][0])->toBe(['label' => 'Adresse IP', 'value' => '192.168.1.10'])
        ->and($nvr['status']['label'])->toBe('Posé');

    // Sous-équipement, depuis un article du stock : jamais de prix
    $site = $this->postJson("/api/v1/installed-systems/{$systemId}/equipment", ['article_id' => $article->id, 'parent_id' => $nvr['id'], 'quantity' => 8])->json('data');
    $camera = collect($site['systems'][0]['equipment'])->firstWhere('parent_id', $nvr['id']);
    expect($camera['name'])->toBe('Caméra dôme 4 MP')->and($camera['article'])->not->toHaveKey('unit_cost')
        ->and($camera['article'])->toMatchArray(['image_url' => null, 'image_padding' => 0])
        ->and($site['equipment_count'])->toBe(9);

    // Pièce d'un autre projet refusée
    $other = Project::factory()->create(['manager_id' => $pm->id]);
    $otherBuilding = $this->postJson("/api/v1/projects/{$other->id}/buildings", ['name' => 'B'])->json('data.buildings.0.id');
    $otherLevel = $this->postJson("/api/v1/buildings/{$otherBuilding}/levels", ['name' => 'R+1'])->json('data.buildings.0.levels.0.id');
    $otherRoom = $this->postJson("/api/v1/levels/{$otherLevel}/rooms", ['name' => 'Bureau'])->json('data.buildings.0.levels.0.rooms.0.id');
    $this->patchJson("/api/v1/equipment/{$nvr['id']}", ['room_id' => $otherRoom])->assertStatus(422);

    // Avancement daté : celui du système est le relevé le plus récent
    $this->postJson("/api/v1/installed-systems/{$systemId}/progress", ['percent' => 40, 'date' => now()->subDays(3)->toDateString(), 'note' => 'Câblage'])->assertCreated();
    $site = $this->postJson("/api/v1/installed-systems/{$systemId}/progress", ['percent' => 75, 'note' => 'Caméras posées'])->json('data');
    expect($site['systems'][0]['progress'])->toBe(75)->and($site['progress'])->toBe(75)
        // + le relevé calculé depuis les équipements (NVR posé, caméras prévues)
        ->and($site['systems'][0]['progress_entries'])->toHaveCount(3)
        ->and(collect($site['systems'][0]['progress_entries'])->firstWhere('source', 'equipment')['percent'])->toBe(6);
    $this->postJson("/api/v1/installed-systems/{$systemId}/progress", ['percent' => 90, 'date' => now()->addDay()->toDateString()])->assertJsonValidationErrors('date');

    // Le chef de projet ne supprime pas (pas de sites.delete)
    $this->deleteJson("/api/v1/equipment/{$nvr['id']}")->assertForbidden();
    Sanctum::actingAs(userWithRole('manager'));
    $site = $this->deleteJson("/api/v1/equipment/{$nvr['id']}")->assertOk()->json('data');
    expect($site['systems'][0]['equipment'])->toBeEmpty();
});

it('laisse le technicien lire le chantier des projets de ses tâches, sans rien modifier', function () {
    $tech = userWithRole('technician');
    $project = Project::factory()->create();
    $elsewhere = Project::factory()->create();
    Task::factory()->create(['project_id' => $project->id])->assignees()->attach($tech->id);

    Sanctum::actingAs(userWithRole('manager'));
    $this->postJson("/api/v1/projects/{$project->id}/installed-systems", ['name' => 'Alarme intrusion'])->assertOk();

    Sanctum::actingAs($tech);
    $this->getJson("/api/v1/projects/{$project->id}/site")->assertOk()
        ->assertJsonPath('data.systems.0.name', 'Alarme intrusion')->assertJsonPath('data.can.manage', false);
    $this->getJson("/api/v1/projects/{$elsewhere->id}/site")->assertForbidden();
    $this->postJson("/api/v1/projects/{$project->id}/buildings", ['name' => 'X'])->assertForbidden();

    // Le comptable n'a pas accès au chantier
    Sanctum::actingAs(userWithRole('accountant'));
    $this->getJson("/api/v1/projects/{$project->id}/site")->assertForbidden();
});

it('rédige un procès-verbal de réception avec réserves, logos et PDF', function () {
    Storage::fake('public');
    Storage::fake('local');
    $pm = userWithRole('project_manager');
    $project = Project::factory()->create(['manager_id' => $pm->id]);
    Sanctum::actingAs($pm);
    $systemId = $this->postJson("/api/v1/projects/{$project->id}/installed-systems", ['name' => 'Détection incendie'])->json('data.systems.0.id');

    $report = $this->postJson("/api/v1/projects/{$project->id}/reception-reports", [
        'title' => 'Réception des travaux de sécurité incendie', 'date' => '2026-11-19', 'status' => 'with_reserves',
        'owner_name' => 'SCI Teranga', 'inspector_name' => 'Veritas',
        'reserves' => [['text' => 'Détecteur du R+1 à remplacer'], ['text' => 'Plan d\'évacuation manquant', 'lifted_at' => '2026-11-20']],
    ])->assertCreated()->json('data');
    expect($report['systems'])->toHaveCount(1)->and($report['systems'][0]['id'])->toBe($systemId)
        ->and($report['status']['label'])->toBe('Réception avec réserves')
        ->and(collect($report['parties'])->firstWhere('key', 'inspector')['name'])->toBe('Veritas');

    $this->post("/api/v1/reception-reports/{$report['id']}/logos/owner", ['logo' => UploadedFile::fake()->image('sci.png')], ['Accept' => 'application/json'])
        ->assertOk()->assertJsonPath('data.parties.1.logo_url', fn ($url) => $url !== null);
    $this->post("/api/v1/reception-reports/{$report['id']}/logos/autre", ['logo' => UploadedFile::fake()->image('x.png')], ['Accept' => 'application/json'])->assertNotFound();
    expect(substr($this->get("/api/v1/reception-reports/{$report['id']}/pdf")->assertOk()->getContent(), 0, 4))->toBe('%PDF');

    $this->getJson("/api/v1/projects/{$project->id}/reception-reports")->assertJsonCount(1, 'data');
    $this->getJson("/api/v1/projects/{$project->id}/site")->assertJsonPath('data.reception_reports_count', 1);
});

it('gère le catalogue des systèmes', function () {
    Sanctum::actingAs(userWithRole('manager'));
    $id = $this->postJson('/api/v1/systems', ['name' => 'Contrôle d\'accès', 'icon' => 'pi-lock'])->assertCreated()->json('data.id');
    $this->getJson('/api/v1/systems')->assertJsonPath('data.0.name', 'Contrôle d\'accès');

    $project = Project::factory()->create();
    $this->postJson("/api/v1/projects/{$project->id}/installed-systems", ['system_id' => $id])->assertOk()
        ->assertJsonPath('data.systems.0.name', 'Contrôle d\'accès')->assertJsonPath('data.systems.0.system.icon', 'pi-lock');

    Sanctum::actingAs(userWithRole('technician'));
    $this->postJson('/api/v1/systems', ['name' => 'X'])->assertForbidden();
});

it('génère les niveaux d\'un bâtiment : sous-sols, RDC, étages, toiture, sans doublon et dans l\'ordre', function () {
    $pm = userWithRole('project_manager');
    $project = Project::factory()->create(['manager_id' => $pm->id]);
    Sanctum::actingAs($pm);
    $site = $this->postJson("/api/v1/projects/{$project->id}/buildings", ['name' => 'Tour B'])->json('data');
    $buildingId = $site['buildings'][0]['id'];
    // Déjà là : R+1 (gardé, sans doublon)
    $this->postJson("/api/v1/buildings/{$buildingId}/levels", ['name' => 'R+1'])->assertOk();

    $site = $this->postJson("/api/v1/buildings/{$buildingId}/levels/generate", ['basements' => 2, 'floors' => 3, 'roof' => true])->assertOk()->json('data');
    expect(collect($site['buildings'][0]['levels'])->pluck('name')->all())->toBe(['SS2', 'SS1', 'RDC', 'R+1', 'R+2', 'R+3', 'Terrasse']);

    $site = $this->postJson("/api/v1/projects/{$project->id}/buildings", ['name' => 'Annexe'])->json('data');
    $annexe = collect($site['buildings'])->firstWhere('name', 'Annexe')['id'];
    $site = $this->postJson("/api/v1/buildings/{$annexe}/levels/generate", ['floors' => 2, 'style' => 'long'])->json('data');
    expect(collect(collect($site['buildings'])->firstWhere('name', 'Annexe')['levels'])->pluck('name')->all())->toBe(['Rez-de-chaussée', '1er étage', '2e étage']);

    $this->postJson("/api/v1/buildings/{$annexe}/levels/generate", ['ground' => false])->assertStatus(422);
    $this->postJson("/api/v1/buildings/{$annexe}/levels/generate", ['floors' => 500])->assertJsonValidationErrors('floors');

    Sanctum::actingAs(userWithRole('technician'));
    $this->postJson("/api/v1/buildings/{$buildingId}/levels/generate", ['floors' => 1])->assertForbidden();
});

it('génère des locaux sur les niveaux choisis, sans doublon', function () {
    $pm = userWithRole('project_manager');
    $project = Project::factory()->create(['manager_id' => $pm->id]);
    Sanctum::actingAs($pm);
    $buildingId = $this->postJson("/api/v1/projects/{$project->id}/buildings", ['name' => 'Tour'])->json('data.buildings.0.id');
    $levels = collect($this->postJson("/api/v1/buildings/{$buildingId}/levels/generate", ['basements' => 1, 'floors' => 1])->json('data.buildings.0.levels'))->pluck('id', 'name');
    // Déjà là : « Bureau 102 » (gardé, sans doublon)
    $this->postJson("/api/v1/levels/{$levels['R+1']}/rooms", ['name' => 'Bureau 102'])->assertOk();

    $site = $this->postJson("/api/v1/buildings/{$buildingId}/rooms/generate", [
        'level_ids' => [$levels['RDC'], $levels['R+1'], $levels['SS1']], 'prefix' => 'Bureau', 'count' => 3, 'numbering' => 'level',
    ])->assertOk()->json('data');
    $rooms = collect($site['buildings'][0]['levels'])->mapWithKeys(fn ($l) => [$l['name'] => collect($l['rooms'])->pluck('name')->all()]);
    expect($rooms['RDC'])->toBe(['Bureau 001', 'Bureau 002', 'Bureau 003'])
        ->and($rooms['R+1'])->toBe(['Bureau 102', 'Bureau 101', 'Bureau 103'])
        ->and($rooms['SS1'])->toBe(['Bureau S101', 'Bureau S102', 'Bureau S103']);

    $site = $this->postJson("/api/v1/buildings/{$buildingId}/rooms/generate", ['level_ids' => [$levels['RDC']], 'prefix' => 'Local', 'count' => 2, 'start' => 4])->json('data');
    expect(collect(collect($site['buildings'][0]['levels'])->firstWhere('name', 'RDC')['rooms'])->pluck('name')->slice(3)->values()->all())->toBe(['Local 4', 'Local 5']);

    // Tout existe déjà ; niveau d'un autre bâtiment ; trop de locaux
    $this->postJson("/api/v1/buildings/{$buildingId}/rooms/generate", ['level_ids' => [$levels['RDC']], 'prefix' => 'Local', 'count' => 2, 'start' => 4])->assertStatus(422);
    $other = $this->postJson("/api/v1/projects/{$project->id}/buildings", ['name' => 'Annexe'])->json('data');
    $otherId = collect($other['buildings'])->firstWhere('name', 'Annexe')['id'];
    $this->postJson("/api/v1/buildings/{$otherId}/rooms/generate", ['level_ids' => [$levels['RDC']], 'count' => 1])->assertJsonValidationErrors('level_ids.0');
    $this->postJson("/api/v1/buildings/{$buildingId}/rooms/generate", ['level_ids' => [$levels['RDC']], 'count' => 500])->assertJsonValidationErrors('count');

    // Locaux non numérotés, seuls ou avec des numérotés
    $site = $this->postJson("/api/v1/buildings/{$buildingId}/rooms/generate", ['level_ids' => [$levels['SS1']], 'names' => [' Local technique ', 'local technique', 'Parking'], 'count' => 0])->assertOk()->json('data');
    expect(collect(collect($site['buildings'][0]['levels'])->firstWhere('name', 'SS1')['rooms'])->pluck('name')->slice(3)->values()->all())->toBe(['Local technique', 'Parking']);
    $this->postJson("/api/v1/buildings/{$buildingId}/rooms/generate", ['level_ids' => [$levels['SS1']], 'names' => ['  '], 'count' => 0])->assertStatus(422);

    expect(\App\Support\RoomNames::generate('R+1', 'Bureau', 2, 1, 'simple', ['Palier', 'Bureau 1']))->toBe(['Palier', 'Bureau 1', 'Bureau 2'])
        ->and(\App\Support\RoomNames::levelCode('Mezzanine'))->toBe('M')
        ->and(\App\Support\RoomNames::levelCode('Terrasse'))->toBe('T')
        ->and(\App\Support\RoomNames::generate('Niveau A', '', 1))->toBe(['1'])
        ->and(\App\Support\RoomNames::generate('Niveau A', '', 1, 1, 'level'))->toBe(['Niveau A-01']);

    Sanctum::actingAs(userWithRole('technician'));
    $this->postJson("/api/v1/buildings/{$buildingId}/rooms/generate", ['level_ids' => [$levels['RDC']], 'count' => 1])->assertForbidden();
});

it('reconnaît le rang des niveaux par leur nom', function () {
    expect(\App\Support\LevelNames::rank('SS2'))->toBe(-2.0)
        ->and(\App\Support\LevelNames::rank('Sous-sol 1'))->toBe(-1.0)
        ->and(\App\Support\LevelNames::rank('RDC'))->toBe(0.0)
        ->and(\App\Support\LevelNames::rank('R+12'))->toBe(12.0)
        ->and(\App\Support\LevelNames::rank('3e étage'))->toBe(3.0)
        ->and(\App\Support\LevelNames::rank('Toiture-terrasse'))->toBe(1000.0)
        ->and(\App\Support\LevelNames::rank('Local technique'))->toBeNull();
});

it('met l\'avancement à jour en fonction de l\'état des équipements', function () {
    $pm = userWithRole('project_manager');
    $project = Project::factory()->create(['manager_id' => $pm->id]);
    Sanctum::actingAs($pm);
    $systemId = $this->postJson("/api/v1/projects/{$project->id}/installed-systems", ['name' => 'Vidéosurveillance'])->json('data.systems.0.id');
    $equipment = fn (array $data) => $this->postJson("/api/v1/installed-systems/{$systemId}/equipment", $data + ['name' => 'Caméra'])->json('data.systems.0');

    // Tout prévu : 0 %, pas de relevé
    $system = $equipment(['quantity' => 4]);
    expect($system['progress'])->toBe(0)->and($system['progress_entries'])->toBeEmpty();
    $cams = $system['equipment'][0]['id'];

    // 4 caméras posées + 1 enregistreur prévu : 4 × 60 / 5 = 48 %
    $equipment(['name' => 'NVR']);
    $site = $this->patchJson("/api/v1/equipment/{$cams}", ['status' => 'installed'])->assertOk()->json('data');
    expect($site['systems'][0]['progress'])->toBe(48)->and($site['progress'])->toBe(48)
        ->and($site['systems'][0]['progress_entries'][0])->toMatchArray(['percent' => 48, 'source' => 'equipment'])
        ->and($site['systems'][0]['progress_entries'][0]['note'])->toBe('Calculé depuis les équipements : 4 posés, 1 prévu (sur 5).');

    // Un seul relevé calculé par jour, remplacé ; mis en service = 100 %, déposé ne compte pas
    $nvr = collect($site['systems'][0]['equipment'])->firstWhere('name', 'NVR')['id'];
    $this->patchJson("/api/v1/equipment/{$cams}", ['status' => 'commissioned']);
    $site = $this->patchJson("/api/v1/equipment/{$nvr}", ['status' => 'removed'])->json('data');
    expect($site['systems'][0]['progress'])->toBe(100)
        ->and(collect($site['systems'][0]['progress_entries'])->where('source', 'equipment'))->toHaveCount(1);

    // Relevé saisi à la main : il passe devant, jusqu'au prochain changement d'équipement
    $site = $this->postJson("/api/v1/installed-systems/{$systemId}/progress", ['percent' => 90, 'note' => 'Réglages en cours'])->json('data');
    expect($site['systems'][0]['progress'])->toBe(90);
    $site = $this->patchJson("/api/v1/equipment/{$cams}", ['status' => 'faulty'])->json('data');
    expect($site['systems'][0]['progress'])->toBe(60);

    // Calcul désactivé : les équipements ne changent plus l'avancement ; réactivé : remis à jour
    $this->patchJson("/api/v1/installed-systems/{$systemId}", ['auto_progress' => false])->assertJsonPath('data.systems.0.auto_progress', false);
    $site = $this->patchJson("/api/v1/equipment/{$cams}", ['status' => 'commissioned'])->json('data');
    expect($site['systems'][0]['progress'])->toBe(60);
    $site = $this->patchJson("/api/v1/installed-systems/{$systemId}", ['auto_progress' => true])->json('data');
    expect($site['systems'][0]['progress'])->toBe(100);
});

it('édite le synoptique d\'un bâtiment en PDF, avec ou sans les équipements', function () {
    $pm = userWithRole('project_manager');
    $project = Project::factory()->create(['manager_id' => $pm->id, 'name' => 'Siège Soleya']);
    Sanctum::actingAs($pm);
    $site = $this->postJson("/api/v1/projects/{$project->id}/buildings", ['name' => 'Tour B'])->json('data');
    $buildingId = $site['buildings'][0]['id'];
    $site = $this->postJson("/api/v1/buildings/{$buildingId}/levels/generate", ['basements' => 1, 'floors' => 2, 'roof' => true])->json('data');
    $levels = collect($site['buildings'][0]['levels'])->keyBy('name');
    $site = $this->postJson("/api/v1/levels/{$levels['RDC']['id']}/rooms", ['name' => 'Accueil'])->json('data');
    $this->postJson("/api/v1/levels/{$levels['RDC']['id']}/rooms", ['name' => 'Local technique']);
    $site = $this->postJson("/api/v1/levels/{$levels['R+1']['id']}/rooms", ['name' => 'Open space'])->json('data');
    $rooms = collect($site['buildings'][0]['levels'])->flatMap(fn ($l) => $l['rooms'])->keyBy('name');
    $video = $this->postJson("/api/v1/projects/{$project->id}/installed-systems", ['name' => 'Vidéosurveillance', 'building_id' => $buildingId])->json('data.systems.0.id');
    $fire = collect($this->postJson("/api/v1/projects/{$project->id}/installed-systems", ['name' => 'Détection incendie', 'building_id' => $buildingId])->json('data.systems'))->firstWhere('name', 'Détection incendie')['id'];
    $this->postJson("/api/v1/installed-systems/{$video}/equipment", ['name' => 'Caméra dôme', 'model' => 'DS-2CD', 'quantity' => 3, 'room_id' => $rooms['Accueil']['id'], 'status' => 'commissioned']);
    $nvr = $this->postJson("/api/v1/installed-systems/{$video}/equipment", ['name' => 'Enregistreur 16 voies', 'room_id' => $rooms['Local technique']['id'], 'status' => 'installed'])->json('data.systems.0.equipment.1.id');
    $this->postJson("/api/v1/installed-systems/{$video}/equipment", ['name' => 'Disque 4 To', 'parent_id' => $nvr, 'quantity' => 2, 'room_id' => $rooms['Local technique']['id']]);
    $this->postJson("/api/v1/installed-systems/{$fire}/equipment", ['name' => 'Détecteur optique', 'quantity' => 6, 'room_id' => $rooms['Open space']['id'], 'status' => 'faulty']);
    $this->postJson("/api/v1/installed-systems/{$fire}/equipment", ['name' => 'Déclencheur manuel', 'level_id' => $levels['SS1']['id']]);
    $this->postJson("/api/v1/installed-systems/{$video}/equipment", ['name' => 'Caméra extérieure', 'quantity' => 2, 'status' => 'installed']);

    $data = \App\Support\BuildingSynoptic::data($project->fresh(), $buildingId, true);
    $tour = $data['buildings'][0];
    expect(collect($tour['levels'])->pluck('name')->all())->toBe(['Terrasse', 'R+2', 'R+1', 'RDC', 'SS1'])
        ->and($tour['ground'])->toBe(4)
        ->and($tour['count'])->toBe(15)
        ->and(collect($tour['levels'][3]['rooms'])->firstWhere('name', 'Accueil')['equipment'][0])->toMatchArray(['name' => 'Caméra dôme', 'quantity' => 3, 'status' => 'Mis en service'])
        ->and($tour['levels'][4]['level_equipment'][0]['name'])->toBe('Déclencheur manuel')
        ->and($tour['unplaced'][0])->toMatchArray(['name' => 'Caméra extérieure', 'quantity' => 2])
        ->and(collect($tour['systems'])->pluck('count', 'name')->all())->toBe(['Vidéosurveillance' => 8, 'Détection incendie' => 7]);

    $with = $this->get("/api/v1/projects/{$project->id}/synoptic?building_id={$buildingId}&equipment=1")->assertOk();
    $without = $this->get("/api/v1/projects/{$project->id}/synoptic")->assertOk();
    expect($with->headers->get('content-type'))->toContain('application/pdf')
        ->and(substr($with->getContent(), 0, 4))->toBe('%PDF')
        ->and(substr($without->getContent(), 0, 4))->toBe('%PDF');

    // Anonyme : ni projet, ni client, ni adresse, ni nom de bâtiment — dans le PDF comme dans le nom du fichier
    $anon = \App\Support\BuildingSynoptic::anonymize($data);
    expect($anon['buildings'][0]['name'])->toBe('Bâtiment')
        ->and($anon['buildings'][0]['description'])->toBeNull()
        ->and($anon['buildings'][0]['levels'])->toBe($tour['levels']);
    $html = view('pdf.synoptic', ['company' => \App\Models\Company::current(), 'currency' => 'XOF', 'logo' => null, 'project' => $project->fresh()->load('client'),
        'anonymous' => true, ...$anon])->render();
    expect($html)->not->toContain($project->name)->not->toContain($tour['name'])->toContain('Caméra dôme');
    if ($project->client) {
        expect($html)->not->toContain($project->client->name);
    }
    $anonPdf = $this->get("/api/v1/projects/{$project->id}/synoptic?building_id={$buildingId}&equipment=1&anonymous=1")->assertOk();
    expect(substr($anonPdf->getContent(), 0, 4))->toBe('%PDF')
        ->and((string) $anonPdf->headers->get('content-disposition'))->toContain('Synoptique anonyme')->not->toContain(\Illuminate\Support\Str::ascii($project->name));

    // Exemples pour la vérification à l'œil (récupérés par l'intégration continue)
    $dir = storage_path('framework/testing/pdf-samples');
    @mkdir($dir, 0777, true);
    file_put_contents("$dir/synoptique-avec-equipements.pdf", \App\Support\QuotePdf::synoptic($project->fresh(), $buildingId, true)->output());
    file_put_contents("$dir/synoptique-anonyme.pdf", \App\Support\QuotePdf::synoptic($project->fresh(), $buildingId, true, true)->output());
    file_put_contents("$dir/synoptique-sans-equipements.pdf", \App\Support\QuotePdf::synoptic($project->fresh(), null, false)->output());
    if (getenv('PDF_SAMPLES_HTML')) {
        // HTML du synoptique dans le journal de la CI (vérification de la mise en page hors CI)
        $html = view('pdf.synoptic', ['company' => \App\Models\Company::current(), 'currency' => 'XOF', 'logo' => null, 'project' => $project->fresh()->load('client'),
            ...\App\Support\BuildingSynoptic::data($project->fresh(), $buildingId, true)])->render();
        fwrite(STDERR, "\n<<<SYNOPTIC_HTML>>>".base64_encode(gzencode($html, 9))."<<<END>>>\n");
    }

    $this->getJson("/api/v1/projects/{$project->id}/synoptic?building_id=99999")->assertJsonValidationErrors('building_id');
    Sanctum::actingAs(userWithRole('technician'));
    $this->get("/api/v1/projects/{$project->id}/synoptic")->assertForbidden();
});

it('joint des documents à un système du chantier et au catalogue des systèmes', function () {
    \Illuminate\Support\Facades\Storage::fake('local');
    $pm = userWithRole('project_manager');
    $project = Project::factory()->create(['manager_id' => $pm->id]);
    Sanctum::actingAs(userWithRole('admin'));
    $catalog = $this->postJson('/api/v1/systems', ['name' => 'Extinction'])->assertCreated()->json('data');
    $this->postJson("/api/v1/systems/{$catalog['id']}/documents", ['file' => UploadedFile::fake()->create('types-extincteurs.pdf', 120, 'application/pdf')])->assertCreated();
    expect(collect($this->getJson('/api/v1/systems')->json('data'))->firstWhere('id', $catalog['id'])['documents_count'])->toBe(1);

    Sanctum::actingAs($pm);
    $site = $this->postJson("/api/v1/projects/{$project->id}/installed-systems", ['system_id' => $catalog['id']])->json('data');
    $installed = $site['systems'][0];
    $this->postJson("/api/v1/installed-systems/{$installed['id']}/documents", ['file' => UploadedFile::fake()->create('schema-extinction.pdf', 80, 'application/pdf')])->assertCreated();
    $site = $this->getJson("/api/v1/projects/{$project->id}/site")->json('data');
    expect($site['systems'][0]['documents_count'])->toBe(1)->and($site['systems'][0]['system']['documents_count'])->toBe(1);
    // Le catalogue se lit, mais ne se modifie pas sans sites.update
    $this->getJson("/api/v1/systems/{$catalog['id']}/documents")->assertOk()->assertJsonCount(1, 'data');

    Sanctum::actingAs(userWithRole('technician'));
    $this->postJson("/api/v1/systems/{$catalog['id']}/documents", ['file' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')])->assertForbidden();
});

it('schématise une baie : éléments par U, sans chevauchement, PDF', function () {
    $pm = userWithRole('project_manager');
    $project = Project::factory()->create(['manager_id' => $pm->id]);
    Sanctum::actingAs($pm);
    $site = $this->postJson("/api/v1/projects/{$project->id}/buildings", ['name' => 'Siège'])->json('data');
    $level = $this->postJson("/api/v1/buildings/{$site['buildings'][0]['id']}/levels", ['name' => 'RDC'])->json('data.buildings.0.levels.0.id');
    $room = $this->postJson("/api/v1/levels/{$level}/rooms", ['name' => 'Local technique'])->json('data.buildings.0.levels.0.rooms.0.id');
    $systemId = $this->postJson("/api/v1/projects/{$project->id}/installed-systems", ['name' => 'Vidéosurveillance'])->json('data.systems.0.id');
    $nvr = $this->postJson("/api/v1/installed-systems/{$systemId}/equipment", ['name' => 'NVR 32 voies', 'model' => 'DS-9632'])->json('data.systems.0.equipment.0.id');

    $site = $this->postJson("/api/v1/projects/{$project->id}/racks", ['name' => 'Baie A', 'height_u' => 24, 'room_id' => $room])->assertCreated()->json('data');
    $rack = $site['racks'][0];
    expect($rack)->toMatchArray(['name' => 'Baie A', 'height_u' => 24, 'room_id' => $room, 'level_id' => $level]);

    $add = fn (array $data) => $this->postJson("/api/v1/racks/{$rack['id']}/items", $data);
    $add(['type' => 'patch_panel', 'position_u' => 24])->assertCreated();
    $add(['type' => 'switch', 'label' => 'Switch PoE 24p', 'position_u' => 22])->assertCreated();
    $site = $add(['type' => 'nvr', 'position_u' => 18, 'equipment_id' => $nvr])->assertCreated()->json('data');
    // NVR : 2 U par défaut (U18–U19)
    expect(collect($site['racks'][0]['items'])->firstWhere('type', 'nvr'))->toMatchArray(['position_u' => 18, 'height_u' => 2, 'equipment_id' => $nvr]);
    $add(['type' => 'ups', 'position_u' => 19])->assertJsonPath('errors.position_u.0', 'Place prise par « Enregistreur (NVR / DVR) » (U18–U19).');
    $add(['type' => 'ups', 'position_u' => 24])->assertJsonValidationErrors('position_u'); // dépasse le haut
    $add(['type' => 'ups', 'position_u' => 19, 'face' => 'rear'])->assertCreated(); // l'arrière est libre
    $add(['type' => 'inconnu', 'position_u' => 1])->assertJsonValidationErrors('type');

    $other = Project::factory()->create(['manager_id' => $pm->id]);
    $otherSystem = $this->postJson("/api/v1/projects/{$other->id}/installed-systems", ['name' => 'X'])->json('data.systems.0.id');
    $foreign = $this->postJson("/api/v1/installed-systems/{$otherSystem}/equipment", ['name' => 'Ailleurs'])->json('data.systems.0.equipment.0.id');
    $add(['type' => 'server', 'position_u' => 5, 'equipment_id' => $foreign])->assertJsonValidationErrors('equipment_id');

    // Déplacer, réduire la baie sous un élément : refusé
    $switch = collect($site['racks'][0]['items'])->firstWhere('type', 'switch')['id'];
    $this->patchJson("/api/v1/rack-items/{$switch}", ['position_u' => 10])->assertOk();
    $this->patchJson("/api/v1/racks/{$rack['id']}", ['height_u' => 20])->assertJsonValidationErrors('height_u');

    $pdf = $this->get("/api/v1/racks/{$rack['id']}/pdf")->assertOk();
    expect(substr($pdf->getContent(), 0, 4))->toBe('%PDF');
    $dir = storage_path('framework/testing/pdf-samples');
    @mkdir($dir, 0777, true);
    file_put_contents("$dir/baie.pdf", $pdf->getContent());
    if (getenv('PDF_SAMPLES_HTML')) {
        $r = \App\Models\Rack::query()->find($rack['id'])->load(['items.equipment.installedSystem:id,name', 'level.building', 'room', 'project.client']);
        $html = view('pdf.rack', ['company' => \App\Models\Company::current(), 'currency' => 'XOF', 'logo' => null, 'rack' => $r, 'project' => $r->project,
            'faces' => ['front' => $r->items->where('face', 'front')->values(), 'rear' => $r->items->where('face', 'rear')->values()], 'place' => 'Siège › RDC › Local technique'])->render();
        fwrite(STDERR, "\n<<<RACK_HTML>>>".base64_encode(gzencode($html, 9))."<<<END>>>\n");
    }

    $this->deleteJson("/api/v1/rack-items/{$switch}")->assertOk();
    Sanctum::actingAs(userWithRole('technician'));
    $this->postJson("/api/v1/racks/{$rack['id']}/items", ['type' => 'shelf', 'position_u' => 1])->assertForbidden();
});

it('donne la photo de l\'article (et sa marge) avec les équipements du chantier, sans prix', function () {
    Storage::fake('public');
    $pm = userWithRole('project_manager');
    $project = Project::factory()->create(['manager_id' => $pm->id]);
    $article = Article::factory()->create(['designation' => 'Détecteur', 'image_path' => 'articles/images/detecteur.png', 'image_padding' => 12, 'unit_cost' => 9000]);

    Sanctum::actingAs($pm);
    $buildingId = $this->postJson("/api/v1/projects/{$project->id}/buildings", ['name' => 'A'])->json('data.buildings.0.id');
    $systemId = $this->postJson("/api/v1/projects/{$project->id}/installed-systems", ['name' => 'Intrusion', 'building_id' => $buildingId])->json('data.systems.0.id');
    $site = $this->postJson("/api/v1/installed-systems/{$systemId}/equipment", ['article_id' => $article->id])->assertCreated()->json('data');

    $equipment = $site['systems'][0]['equipment'][0];
    expect($equipment['article']['image_url'])->toEndWith('articles/images/detecteur.png')
        ->and($equipment['article']['image_padding'])->toBe(12)
        ->and($equipment['article'])->not->toHaveKey('unit_cost')->not->toHaveKey('unit_price');
});
