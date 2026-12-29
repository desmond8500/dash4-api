<?php

use App\Models\Article;
use App\Models\Client;
use App\Models\Project;
use App\Notifications\LowStockNotification;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

it('crée un article avec marque, fournisseur et stock de départ', function () {
    Sanctum::actingAs(userWithRole('storekeeper'));
    $brand = $this->postJson('/api/v1/brands', ['name' => 'Hikvision'])->assertCreated()->json('data');
    $provider = $this->postJson('/api/v1/providers', ['name' => 'Sénégal Sécurité', 'phone' => '+221 33 800 00 00'])->assertCreated()->json('data');
    $this->postJson('/api/v1/brands', ['name' => 'Hikvision'])->assertJsonPath('errors.name.0', 'Cette marque existe déjà.');

    $article = $this->postJson('/api/v1/articles', [
        'designation' => 'Caméra dôme 4 MP', 'reference' => 'DS-2CD1143', 'barcode' => '6941264012345', 'category' => 'device',
        'unit' => 'u', 'brand_id' => $brand['id'], 'provider_id' => $provider['id'],
        'unit_cost' => 35000, 'coefficient' => 1.6, 'min_quantity' => 5, 'initial_quantity' => 12,
    ])->assertCreated()->json('data');

    expect($article)->toMatchArray(['quantity' => 12, 'is_low' => false, 'unit_cost' => 35000, 'coefficient' => 1.6, 'stock_value' => 420000])
        ->and($article['brand']['name'])->toBe('Hikvision')
        ->and($article['movements'][0]['reason'])->toBe('Stock de départ');
    $this->getJson('/api/v1/articles?barcode=6941264012345')->assertJsonCount(1, 'data');
    $this->deleteJson("/api/v1/brands/{$brand['id']}")->assertStatus(422);
});

it('duplique un article sans son code-barres, son image ni sa quantité', function () {
    Sanctum::actingAs(userWithRole('storekeeper'));
    $article = Article::factory()->inStock(8)->create([
        'designation' => 'Caméra dôme 4 MP', 'barcode' => '6941264099999', 'unit_cost' => 35000, 'coefficient' => 1.6,
    ]);

    $copy = $this->postJson("/api/v1/articles/{$article->id}/duplicate")->assertCreated()->json('data');

    expect($copy)->toMatchArray(['designation' => 'Caméra dôme 4 MP (copie)', 'unit_cost' => 35000, 'coefficient' => 1.6, 'quantity' => 0, 'barcode' => null, 'image_url' => null])
        ->and($copy['id'])->not->toBe($article->id);
    $this->getJson('/api/v1/articles')->assertJsonCount(2, 'data');

    Sanctum::actingAs(userWithRole('technician'));
    $this->postJson("/api/v1/articles/{$article->id}/duplicate")->assertForbidden();
});

it('ne montre jamais ni prix ni coût à un technicien, et le prix sans le coût à un chef de projet', function () {
    $article = Article::factory()->inStock(3)->create();

    Sanctum::actingAs(userWithRole('technician'));
    $data = $this->getJson("/api/v1/articles/{$article->id}")->assertOk()->json('data');
    expect($data)->not->toHaveKeys(['unit_price', 'unit_cost', 'coefficient', 'stock_value'])->and($data['quantity'])->toEqual(3);
    $this->postJson("/api/v1/articles/{$article->id}/movements", ['type' => 'out', 'quantity' => 1])->assertForbidden();

    Sanctum::actingAs(userWithRole('project_manager'));
    $data = $this->getJson("/api/v1/articles/{$article->id}")->json('data');
    expect($data['unit_price'])->toBe(75000)->and($data)->not->toHaveKey('unit_cost');
});

it('enregistre entrées, sorties et inventaires, et refuse une sortie au-delà du stock', function () {
    $user = userWithRole('storekeeper');
    Sanctum::actingAs($user);
    $article = Article::factory()->inStock(10)->create();
    $project = Project::factory()->create();

    $this->postJson("/api/v1/articles/{$article->id}/movements", ['type' => 'in', 'quantity' => 5, 'reason' => 'Retour chantier'])
        ->assertCreated()->assertJsonPath('data.quantity', 15);
    $this->postJson("/api/v1/articles/{$article->id}/movements", ['type' => 'out', 'quantity' => 4, 'project_id' => $project->id])
        ->assertJsonPath('data.quantity', 11)->assertJsonPath('data.movements.0.project.id', $project->id);
    $this->postJson("/api/v1/articles/{$article->id}/movements", ['type' => 'out', 'quantity' => 20])
        ->assertStatus(422)->assertJsonPath('message', "Stock insuffisant pour « {$article->designation} » : 11 en stock, 20 demandé(s).");
    $this->postJson("/api/v1/articles/{$article->id}/movements", ['type' => 'inventory', 'quantity' => 9])
        ->assertJsonPath('data.quantity', 9)->assertJsonPath('data.movements.0.quantity', -2)->assertJsonPath('data.movements.0.type.label', 'Inventaire');

    // La quantité ne se modifie pas directement
    $this->patchJson("/api/v1/articles/{$article->id}", ['quantity' => 100])->assertOk();
    expect($article->refresh()->quantity)->toEqual(9);

    // Envoi hors ligne rejoué : pas de doublon
    $uuid = (string) Str::uuid();
    $this->postJson("/api/v1/articles/{$article->id}/movements", ['type' => 'out', 'quantity' => 1, 'client_uuid' => $uuid])->assertCreated();
    $this->postJson("/api/v1/articles/{$article->id}/movements", ['type' => 'out', 'quantity' => 1, 'client_uuid' => $uuid])->assertOk();
    expect($article->refresh()->quantity)->toEqual(8);
});

it('prévient quand un article passe sous son seuil, une seule fois', function () {
    Notification::fake();
    $keeper = userWithRole('storekeeper');
    $admin = userWithRole('admin');
    Sanctum::actingAs($keeper);
    $article = Article::factory()->inStock(6, 5)->create();

    $this->postJson("/api/v1/articles/{$article->id}/movements", ['type' => 'out', 'quantity' => 2]);
    $this->postJson("/api/v1/articles/{$article->id}/movements", ['type' => 'out', 'quantity' => 1]);

    Notification::assertSentToTimes($keeper, LowStockNotification::class, 1);
    Notification::assertSentTo($admin, LowStockNotification::class);
    $this->getJson('/api/v1/articles?low=1')->assertJsonCount(1, 'data')->assertJsonPath('data.0.is_low', true);
    $this->getJson('/api/v1/articles/summary')->assertJsonPath('data.low', 1);
});

it('remplit une ligne de devis depuis un article du stock', function () {
    Sanctum::actingAs(userWithRole('sales'));
    $article = Article::factory()->create(['designation' => 'NVR 8 voies', 'category' => 'central', 'unit_cost' => 100000, 'coefficient' => 1.3]);
    $quote = $this->postJson('/api/v1/quotes', ['client_id' => Client::factory()->create()->id, 'title' => 'Vidéo'])->json('data');

    $line = $this->postJson("/api/v1/quote-sections/{$quote['sections'][0]['id']}/lines", ['article_id' => $article->id, 'quantity' => 2])
        ->assertOk()->json('data.sections.0.lines.0');

    expect($line)->toMatchArray(['article_id' => $article->id, 'designation' => 'NVR 8 voies', 'unit_cost' => 100000, 'coefficient' => 1.3, 'unit_price' => 130000, 'line_total' => 260000])
        ->and($line['category']['value'])->toBe('central');
});

it('sort le matériel d\'un bordereau livré du stock, et le remet en stock à l\'annulation', function () {
    Sanctum::actingAs(userWithRole('sales'));
    $nvr = Article::factory()->inStock(3)->create(['category' => 'central']);
    $cam = Article::factory()->inStock(1)->create(['category' => 'device']);
    $client = Client::factory()->create();
    $project = Project::factory()->create(['client_id' => $client->id]);
    $quote = $this->postJson('/api/v1/quotes', ['client_id' => $client->id, 'project_id' => $project->id, 'title' => 'Vidéo'])->json('data');
    $section = $quote['sections'][0]['id'];
    $this->postJson("/api/v1/quote-sections/{$section}/lines", ['article_id' => $nvr->id, 'quantity' => 1]);
    $this->postJson("/api/v1/quote-sections/{$section}/lines", ['article_id' => $cam->id, 'quantity' => 2]);
    $this->postJson("/api/v1/quote-sections/{$section}/lines", ['designation' => 'Câble libre', 'category' => 'cable', 'quantity' => 50]);

    $note = $this->postJson("/api/v1/quotes/{$quote['id']}/delivery-notes")->json('data.delivery_notes.0');
    expect(collect($note['lines'])->pluck('article_id')->all())->toBe([$nvr->id, $cam->id, null]);

    Sanctum::actingAs(userWithRole('storekeeper'));
    $this->postJson("/api/v1/delivery-notes/{$note['id']}/release")->assertStatus(422)
        ->assertJsonPath('message', "Stock insuffisant : {$cam->designation} (1 en stock, 2 à sortir).");
    expect($nvr->refresh()->quantity)->toEqual(3);

    $cam->forceFill(['quantity' => 5])->save();
    $this->postJson("/api/v1/delivery-notes/{$note['id']}/release")->assertOk();
    expect($nvr->refresh()->quantity)->toEqual(2)->and($cam->refresh()->quantity)->toEqual(3)
        ->and($cam->movements()->first()->project_id)->toBe($project->id);
    $this->postJson("/api/v1/delivery-notes/{$note['id']}/release")->assertStatus(422);

    Sanctum::actingAs(userWithRole('sales'));
    $this->deleteJson("/api/v1/delivery-notes/{$note['id']}")->assertStatus(422);
    $this->postJson("/api/v1/delivery-notes/{$note['id']}/restock")->assertOk();
    expect($nvr->refresh()->quantity)->toEqual(3)->and($cam->refresh()->quantity)->toEqual(5);
    $this->getJson("/api/v1/stock-movements?article_id={$cam->id}")->assertJsonCount(2, 'data')->assertJsonPath('data.0.source.number', $note['number']);
});

it('gère les articles liés', function () {
    Sanctum::actingAs(userWithRole('storekeeper'));
    $camera = Article::factory()->create();
    $bracket = Article::factory()->create(['designation' => 'Support mural']);

    $this->putJson("/api/v1/articles/{$camera->id}/dependencies", ['items' => [['article_id' => $bracket->id, 'quantity' => 1]]])
        ->assertJsonPath('data.dependencies.0.designation', 'Support mural');
    $this->putJson("/api/v1/articles/{$camera->id}/dependencies", ['items' => [['article_id' => $camera->id, 'quantity' => 1]]])
        ->assertJsonPath('errors', fn ($e) => str_contains(json_encode($e, JSON_UNESCAPED_UNICODE), 'lui-même'));
});

it('donne un logo, des liens et des documents aux marques, un logo et une position aux fournisseurs', function () {
    Illuminate\Support\Facades\Storage::fake('public');
    Sanctum::actingAs(userWithRole('storekeeper'));
    $brand = $this->postJson('/api/v1/brands', ['name' => 'Dahua'])->json('data');
    Article::factory()->count(2)->create(['brand_id' => $brand['id']]);

    $logo = Illuminate\Http\UploadedFile::fake()->image('logo.png', 200, 80);
    $this->post("/api/v1/brands/{$brand['id']}/logo", ['logo' => $logo], ['Accept' => 'application/json'])
        ->assertOk()->assertJsonPath('data.logo_url', fn ($url) => str_contains($url, 'brands/logos/'));
    $this->postJson("/api/v1/brands/{$brand['id']}/links", ['url' => 'https://www.dahuasecurity.com', 'label' => 'Site'])->assertCreated();
    $this->getJson("/api/v1/brands/{$brand['id']}")->assertJsonPath('data.articles_count', 2);
    $this->getJson("/api/v1/articles?brand_id={$brand['id']}")->assertJsonCount(2, 'data');

    $provider = $this->postJson('/api/v1/providers', ['name' => 'Sénégal Sécurité', 'latitude' => 14.7167, 'longitude' => -17.4677])
        ->assertCreated()->json('data');
    expect($provider)->toMatchArray(['latitude' => 14.7167, 'longitude' => -17.4677]);
    $this->postJson('/api/v1/providers', ['name' => 'X', 'latitude' => 14.7])->assertJsonValidationErrors('longitude');
    $this->post("/api/v1/providers/{$provider['id']}/logo", ['logo' => Illuminate\Http\UploadedFile::fake()->image('l.jpg')], ['Accept' => 'application/json'])
        ->assertOk()->assertJsonPath('data.purchases_count', 0);
    $this->deleteJson("/api/v1/providers/{$provider['id']}/logo")->assertJsonPath('data.logo_url', null);
});

it('range les articles par emplacement', function () {
    Sanctum::actingAs(userWithRole('storekeeper'));
    $shelf = $this->postJson('/api/v1/storage-locations', ['name' => 'Étagère A — rayon 2', 'code' => 'A2'])->assertCreated()->json('data');
    $this->postJson('/api/v1/storage-locations', ['name' => 'Étagère A — rayon 2'])->assertJsonPath('errors.name.0', 'Cet emplacement existe déjà.');

    $camera = $this->postJson('/api/v1/articles', ['designation' => 'Caméra dôme', 'storage_location_id' => $shelf['id'], 'initial_quantity' => 6])->json('data');
    $this->postJson('/api/v1/articles', ['designation' => 'Câble', 'storage_location_id' => $shelf['id'], 'initial_quantity' => 2.5]);
    Article::factory()->create(['designation' => 'Ailleurs']);

    expect($camera['storage_location']['name'])->toBe('Étagère A — rayon 2')->and($camera['location'])->toBe('Étagère A — rayon 2');
    $this->getJson("/api/v1/storage-locations/{$shelf['id']}")->assertJsonPath('data.articles_count', 2)->assertJsonPath('data.units', 8.5);
    $this->getJson("/api/v1/articles?storage_location_id={$shelf['id']}")->assertJsonCount(2, 'data');
    $this->getJson('/api/v1/articles?search=rayon 2')->assertJsonCount(2, 'data');
    $this->deleteJson("/api/v1/storage-locations/{$shelf['id']}")->assertStatus(422);

    Sanctum::actingAs(userWithRole('technician'));
    $this->getJson('/api/v1/storage-locations')->assertOk();
    $this->postJson('/api/v1/storage-locations', ['name' => 'X'])->assertForbidden();
});

it('imbrique les emplacements : chemin, sous-emplacements, totaux, déplacement sans boucle', function () {
    Sanctum::actingAs(userWithRole('storekeeper'));
    $store = $this->postJson('/api/v1/storage-locations', ['name' => 'Magasin'])->assertCreated()->json('data');
    $cabinetA = $this->postJson('/api/v1/storage-locations', ['name' => 'Armoire A', 'parent_id' => $store['id']])->assertCreated()->json('data');
    $cabinetB = $this->postJson('/api/v1/storage-locations', ['name' => 'Armoire B', 'parent_id' => $store['id']])->json('data');
    $shelfA = $this->postJson('/api/v1/storage-locations', ['name' => 'Étagère 1', 'parent_id' => $cabinetA['id']])->assertCreated()->json('data');
    // Même nom ailleurs : permis ; au même endroit : refusé
    $this->postJson('/api/v1/storage-locations', ['name' => 'Étagère 1', 'parent_id' => $cabinetB['id']])->assertCreated();
    $this->postJson('/api/v1/storage-locations', ['name' => 'Étagère 1', 'parent_id' => $cabinetA['id']])->assertJsonPath('errors.name.0', 'Cet emplacement existe déjà à cet endroit.');

    expect($shelfA)->toMatchArray(['parent_id' => $cabinetA['id'], 'path' => 'Magasin › Armoire A › Étagère 1', 'depth' => 2])
        ->and($shelfA['ancestors'])->toBe([['id' => $store['id'], 'name' => 'Magasin'], ['id' => $cabinetA['id'], 'name' => 'Armoire A']]);

    $camera = $this->postJson('/api/v1/articles', ['designation' => 'Caméra dôme', 'storage_location_id' => $shelfA['id'], 'initial_quantity' => 6])->json('data');
    $this->postJson('/api/v1/articles', ['designation' => 'Câble', 'storage_location_id' => $cabinetA['id'], 'initial_quantity' => 2]);
    expect($camera['location'])->toBe('Magasin › Armoire A › Étagère 1')->and($camera['storage_location']['path'])->toBe('Magasin › Armoire A › Étagère 1');

    $shown = $this->getJson("/api/v1/storage-locations/{$store['id']}")->assertOk()->json('data');
    expect($shown)->toMatchArray(['articles_count' => 0, 'total_articles_count' => 2, 'total_units' => 8.0, 'children_count' => 2])
        ->and(collect($shown['children'])->pluck('name')->all())->toBe(['Armoire A', 'Armoire B']);
    $list = $this->getJson('/api/v1/storage-locations')->json('data');
    expect(collect($list)->pluck('path')->all())->toBe(['Magasin', 'Magasin › Armoire A', 'Magasin › Armoire A › Étagère 1', 'Magasin › Armoire B', 'Magasin › Armoire B › Étagère 1']);

    $this->getJson("/api/v1/articles?storage_location_id={$store['id']}")->assertJsonCount(0, 'data');
    $this->getJson("/api/v1/articles?storage_location_id={$store['id']}&nested=1")->assertJsonCount(2, 'data');
    $this->getJson('/api/v1/articles?search=Armoire A')->assertJsonCount(2, 'data');

    // Pas de boucle ; un parent avec des sous-emplacements ne se supprime pas
    $this->patchJson("/api/v1/storage-locations/{$store['id']}", ['parent_id' => $shelfA['id']])->assertJsonValidationErrors('parent_id');
    $this->patchJson("/api/v1/storage-locations/{$cabinetA['id']}", ['parent_id' => $cabinetA['id']])->assertJsonValidationErrors('parent_id');
    $this->deleteJson("/api/v1/storage-locations/{$cabinetB['id']}")->assertStatus(422);
    // Déplacer une armoire à la racine
    $this->patchJson("/api/v1/storage-locations/{$cabinetA['id']}", ['parent_id' => null])->assertOk()->assertJsonPath('data.path', 'Armoire A');
    $this->getJson("/api/v1/articles/{$camera['id']}")->assertJsonPath('data.location', 'Armoire A › Étagère 1');
});

it('cherche dans les mouvements de stock par article ou par motif', function () {
    Sanctum::actingAs(userWithRole('storekeeper'));
    $dome = \App\Models\Article::factory()->create(['designation' => 'Caméra dôme', 'reference' => 'DS-1']);
    $cable = \App\Models\Article::factory()->create(['designation' => 'Câble UTP']);
    $this->postJson("/api/v1/articles/{$dome->id}/movements", ['type' => 'in', 'quantity' => 5, 'reason' => 'Livraison Sonatel'])->assertSuccessful();
    $this->postJson("/api/v1/articles/{$cable->id}/movements", ['type' => 'in', 'quantity' => 100, 'reason' => 'Inventaire'])->assertSuccessful();

    $this->getJson('/api/v1/stock-movements?search=ds-1')->assertJsonCount(1, 'data')->assertJsonPath('data.0.article.id', $dome->id);
    $this->getJson('/api/v1/stock-movements?search=sonatel')->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/stock-movements?search=inventaire utp')->assertJsonCount(1, 'data')->assertJsonPath('data.0.article.id', $cable->id);
});

it("trie les articles par date d'ajout et ne garde que ceux sans photo", function () {
    Sanctum::actingAs(userWithRole('storekeeper'));
    $old = Article::factory()->create(['designation' => 'B ancien', 'image_path' => 'articles/b.jpg', 'created_at' => now()->subDays(10)]);
    $mid = Article::factory()->create(['designation' => 'C milieu', 'image_path' => null, 'created_at' => now()->subDays(5)]);
    $new = Article::factory()->create(['designation' => 'A récent', 'image_path' => '', 'created_at' => now()->subDay()]);

    expect($this->getJson('/api/v1/articles')->json('data.*.id'))->toBe([$new->id, $old->id, $mid->id])
        ->and($this->getJson('/api/v1/articles?sort=recent')->json('data.*.id'))->toBe([$new->id, $mid->id, $old->id])
        ->and($this->getJson('/api/v1/articles?sort=oldest')->json('data.*.id'))->toBe([$old->id, $mid->id, $new->id])
        ->and($this->getJson('/api/v1/articles?without_image=1&sort=oldest')->json('data.*.id'))->toBe([$mid->id, $new->id]);
});

it("tient un stock d'occasion à part : entrées, sorties, inventaire, sans seuil ni mélange avec le neuf", function () {
    Notification::fake();
    Sanctum::actingAs(userWithRole('storekeeper'));
    $cam = Article::factory()->inStock(4)->create(['min_quantity' => 2]);

    // Caméras déposées d'un chantier : stock d'occasion
    $this->postJson("/api/v1/articles/{$cam->id}/movements", ['type' => 'in', 'condition' => 'used', 'quantity' => 3, 'reason' => 'Dépose chantier'])
        ->assertCreated()->assertJsonPath('data.quantity', 4)->assertJsonPath('data.used_quantity', 3);
    $this->postJson("/api/v1/articles/{$cam->id}/movements", ['type' => 'out', 'condition' => 'used', 'quantity' => 5])
        ->assertStatus(422)->assertJsonPath('message', "Stock d'occasion insuffisant pour « {$cam->designation} » : 3 en stock, 5 demandé(s).");
    $this->postJson("/api/v1/articles/{$cam->id}/movements", ['type' => 'out', 'condition' => 'used', 'quantity' => 2])->assertJsonPath('data.used_quantity', 1);
    // Inventaire de l'occasion : seule la quantité d'occasion change ; pas d'alerte de seuil
    $this->postJson("/api/v1/articles/{$cam->id}/movements", ['type' => 'inventory', 'condition' => 'used', 'quantity' => 0])
        ->assertJsonPath('data.used_quantity', 0)->assertJsonPath('data.quantity', 4);
    Notification::assertNothingSent();

    $this->getJson("/api/v1/stock-movements?article_id={$cam->id}&condition=used")
        ->assertJsonCount(3, 'data')->assertJsonPath('data.0.condition.label', 'Occasion');
    $this->postJson("/api/v1/articles/{$cam->id}/movements", ['type' => 'in', 'condition' => 'used', 'quantity' => 1]);
    expect($this->getJson('/api/v1/articles?used=1')->json('data.*.id'))->toBe([$cam->id]);
});

it("sort une ligne de bordereau du stock d'occasion et l'y remet à l'annulation", function () {
    Sanctum::actingAs(userWithRole('sales'));
    $cam = Article::factory()->inStock(5)->create(['category' => 'device']);
    $cam->forceFill(['used_quantity' => 1])->save();
    $client = Client::factory()->create();
    $quote = $this->postJson('/api/v1/quotes', ['client_id' => $client->id, 'title' => 'Dépannage'])->json('data');
    $note = $this->postJson("/api/v1/quotes/{$quote['id']}/delivery-notes", ['lines' => [
        ['article_id' => $cam->id, 'designation' => 'Caméra', 'quantity' => 2],
        ['article_id' => $cam->id, 'designation' => 'Caméra récupérée', 'quantity' => 2, 'condition' => 'used'],
    ]])->json('data.delivery_notes.0');
    expect($note['lines'][1]['condition'])->toBe('used');

    Sanctum::actingAs(userWithRole('storekeeper'));
    $this->postJson("/api/v1/delivery-notes/{$note['id']}/release")->assertStatus(422)
        ->assertJsonPath('message', "Stock insuffisant : {$cam->designation} (1 en stock d'occasion, 2 à sortir).");
    $cam->forceFill(['used_quantity' => 3])->save();
    $this->postJson("/api/v1/delivery-notes/{$note['id']}/release")->assertOk();
    expect($cam->refresh()->quantity)->toEqual(3)->and($cam->used_quantity)->toEqual(1);

    $this->postJson("/api/v1/delivery-notes/{$note['id']}/restock")->assertOk();
    expect($cam->refresh()->quantity)->toEqual(5)->and($cam->used_quantity)->toEqual(3);
});

it("sert l'image d'un article pour la retoucher, et répond 404 sans image", function () {
    Illuminate\Support\Facades\Storage::fake('public');
    Sanctum::actingAs(userWithRole('storekeeper'));
    $article = Article::factory()->create();
    $this->getJson("/api/v1/articles/{$article->id}/image")->assertNotFound()->assertJsonPath('message', "Cet article n'a pas d'image.");

    $this->post("/api/v1/articles/{$article->id}/image", ['image' => Illuminate\Http\UploadedFile::fake()->image('photo.png', 120, 80)], ['Accept' => 'application/json'])
        ->assertOk();
    $response = $this->get("/api/v1/articles/{$article->id}/image");
    $response->assertOk();
    expect($response->headers->get('Content-Type'))->toStartWith('image/png')
        ->and(strlen($response->streamedContent()))->toBeGreaterThan(0);

    // Un technicien voit l'article, donc son image (sans prix ni coût : ce n'est qu'une photo)
    Sanctum::actingAs(userWithRole('technician'));
    $this->get("/api/v1/articles/{$article->id}/image")->assertOk();
});

it('donne 1,2 comme coefficient à un nouvel article sans coefficient', function () {
    // Le comptable consulte le stock, sans rien y créer
    Sanctum::actingAs(userWithRole('accountant'));
    $this->postJson('/api/v1/articles', ['designation' => 'Détecteur de mouvement', 'unit_cost' => 10000])->assertForbidden();

    Sanctum::actingAs(userWithRole('manager'));
    $article = $this->postJson('/api/v1/articles', ['designation' => 'Détecteur de mouvement', 'unit_cost' => 10000])->assertCreated()->json('data');
    expect($article['coefficient'])->toEqual(1.2)->and($article['unit_price'])->toEqual(12000)
        ->and(\App\Models\Article::DEFAULT_COEFFICIENT)->toBe(1.2);
});
