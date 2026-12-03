<?php

use App\Models\Article;
use App\Models\Client;
use App\Models\Quote;
use App\Models\SiteSurvey;
use App\Support\SiteSurveyTree;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

function surveyPayload(array $nodes = [], array $extra = []): array
{
    return [
        'title' => 'Immeuble Selany',
        'prospect' => ['name' => 'SCI Selany', 'contact_name' => 'Awa Ndiaye', 'phone' => '77 000 00 00', 'email' => 'awa@selany.sn'],
        'address' => 'Point E, Dakar',
        'nodes' => $nodes,
        ...$extra,
    ];
}

it('enregistre la carte par uuid : création puis remplacement, rejouable sans doublon', function () {
    Sanctum::actingAs(userWithRole('sales'));
    $uuid = (string) Str::uuid();
    $nodes = [['id' => 'a', 'label' => 'Vidéosurveillance'], ['id' => 'b', 'parent_id' => 'a', 'label' => 'RDC']];

    $this->putJson("/api/v1/site-surveys/{$uuid}", surveyPayload($nodes))->assertCreated()
        ->assertJsonPath('data.revision', 1)->assertJsonPath('data.prospect.name', 'SCI Selany')
        ->assertJsonPath('data.nodes.1.parent_id', 'a')->assertJsonPath('data.visited_at', today()->toDateString());
    $this->putJson("/api/v1/site-surveys/{$uuid}", surveyPayload($nodes))->assertOk()->assertJsonPath('data.revision', 2);
    expect(SiteSurvey::count())->toBe(1);

    $this->getJson('/api/v1/site-surveys')->assertOk()->assertJsonCount(1, 'data')->assertJsonStructure(['meta' => ['server_time']]);
    $this->getJson("/api/v1/site-surveys/{$uuid}")->assertOk()->assertJsonPath('data.title', 'Immeuble Selany');

    $this->deleteJson("/api/v1/site-surveys/{$uuid}")->assertOk();
    $this->deleteJson("/api/v1/site-surveys/{$uuid}")->assertOk();
    $this->putJson("/api/v1/site-surveys/{$uuid}", surveyPayload($nodes))->assertStatus(410);
});

it('nettoie un arbre reçu hors ligne : parent inconnu, boucle, doublon', function () {
    $nodes = SiteSurveyTree::normalize([
        ['id' => 'a', 'parent_id' => 'b', 'label' => 'A'],
        ['id' => 'b', 'parent_id' => 'a', 'label' => 'B'],
        ['id' => 'c', 'parent_id' => 'zz', 'label' => 'C'],
        ['id' => 'c', 'label' => 'doublon'],
        ['id' => 'd', 'parent_id' => 'd', 'label' => 'D'],
    ]);
    $byId = collect($nodes)->keyBy('id');
    expect($nodes)->toHaveCount(4)
        ->and($byId['c']['parent_id'])->toBeNull()
        ->and($byId['d']['parent_id'])->toBeNull()
        ->and([$byId['a']['parent_id'], $byId['b']['parent_id']])->toContain(null);
});

it('limite le technicien à ses visites, sans prix', function () {
    $tech = userWithRole('technician');
    $other = userWithRole('technician');
    $article = Article::factory()->create(['designation' => 'Détecteur optique']);
    Sanctum::actingAs($tech);
    $uuid = (string) Str::uuid();
    $res = $this->putJson("/api/v1/site-surveys/{$uuid}", surveyPayload([['id' => 'a', 'label' => 'Détection', 'article_id' => $article->id, 'quantity' => 12]]))
        ->assertCreated()->assertJsonPath('data.nodes.0.article.designation', 'Détecteur optique');
    expect(json_encode($res->json()))->not->toContain('unit_cost')->not->toContain('coefficient');
    $this->postJson("/api/v1/site-surveys/{$uuid}/quote")->assertForbidden();

    Sanctum::actingAs($other);
    $this->getJson('/api/v1/site-surveys')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("/api/v1/site-surveys/{$uuid}")->assertForbidden();
    $this->putJson("/api/v1/site-surveys/{$uuid}", surveyPayload([]))->assertForbidden();

    Sanctum::actingAs(userWithRole('accountant'));
    $this->getJson('/api/v1/site-surveys')->assertForbidden();
});

it('génère le devis : branches en sections, feuilles en lignes, client créé depuis le prospect', function () {
    Sanctum::actingAs(userWithRole('sales'));
    $camera = Article::factory()->create(['designation' => 'Caméra dôme 4 MP', 'unit_cost' => 100000, 'coefficient' => 1.5]);
    $nvr = Article::factory()->create(['designation' => 'Enregistreur 16 voies', 'unit_cost' => 200000, 'coefficient' => 1.2]);
    $uuid = (string) Str::uuid();
    $this->putJson("/api/v1/site-surveys/{$uuid}", surveyPayload([
        ['id' => 'v', 'label' => 'Vidéosurveillance', 'position' => 0],
        ['id' => 'r', 'parent_id' => 'v', 'label' => 'RDC', 'position' => 0],
        ['id' => 'c1', 'parent_id' => 'r', 'label' => 'Hall', 'article_id' => $camera->id, 'quantity' => 3, 'notes' => 'Fixation plafond'],
        ['id' => 'n', 'parent_id' => 'v', 'label' => 'Enregistreur', 'article_id' => $nvr->id, 'position' => 1],
        ['id' => 'i', 'label' => 'Incendie', 'position' => 1],
        ['id' => 'x', 'parent_id' => 'i', 'label' => 'Câblage', 'quantity' => 150, 'unit' => 'm'],
        ['id' => 'e', 'label' => 'Idée sans quantité', 'position' => 2],
        ['id' => 'm', 'label' => 'Main d\'œuvre', 'quantity' => 2, 'unit' => 'j', 'position' => 3],
    ]))->assertCreated();

    $res = $this->postJson("/api/v1/site-surveys/{$uuid}/quote")->assertCreated()->assertJsonPath('data.client.name', 'SCI Selany');
    $quote = Quote::with('sections.lines')->findOrFail($res->json('quote.id'));
    expect($quote->title)->toBe('Immeuble Selany')
        ->and($quote->sections->pluck('title')->all())->toBe(['Vidéosurveillance — RDC', 'Vidéosurveillance', 'Incendie', 'Divers']);
    $hall = $quote->sections[0]->lines[0];
    expect($hall->designation)->toBe('Caméra dôme 4 MP')->and($hall->quantity)->toBe(3.0)
        ->and($hall->unit_price)->toBe(150000)->and($hall->comment)->toBe("Hall\nFixation plafond")
        ->and($quote->sections[1]->lines[0]->quantity)->toBe(1.0)
        ->and($quote->sections[2]->lines[0]->designation)->toBe('Câblage')
        ->and($quote->sections[2]->lines[0]->unit)->toBe('m')
        ->and($quote->sections[2]->lines[0]->unit_price)->toBe(0);

    $client = Client::where('name', 'SCI Selany')->firstOrFail();
    expect($client->address)->toBe('Point E, Dakar')->and($client->contacts()->first()->firstname)->toBe('Awa');
    expect(SiteSurvey::first()->quote_id)->toBe($quote->id);

    // Rejouée par la file d'attente du téléphone : un seul devis
    $key = (string) Str::uuid();
    $first = $this->postJson("/api/v1/site-surveys/{$uuid}/quote", ['client_uuid' => $key])->assertCreated()->json('quote.id');
    $this->postJson("/api/v1/site-surveys/{$uuid}/quote", ['client_uuid' => $key])->assertOk()->assertJsonPath('quote.id', $first);
    expect(Quote::count())->toBe(2);

    // Carte sans article ni quantité : rien à chiffrer
    $empty = (string) Str::uuid();
    $this->putJson("/api/v1/site-surveys/{$empty}", surveyPayload([['id' => 'a', 'label' => 'Idée']]))->assertCreated();
    $this->postJson("/api/v1/site-surveys/{$empty}/quote")->assertStatus(422);
});
