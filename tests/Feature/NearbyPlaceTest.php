<?php

use App\Models\Article;
use App\Models\Project;
use App\Models\Provider;
use App\Models\Task;
use Laravel\Sanctum\Sanctum;

it('donne au technicien les chantiers de ses tâches ouvertes, sans fournisseurs', function () {
    $tech = userWithRole('technician');
    $other = userWithRole('technician');
    $site = Project::factory()->create(['name' => 'Siège Soleya', 'latitude' => 14.6937, 'longitude' => -17.4441]);
    $noGps = Project::factory()->create(['name' => 'Entrepôt Nord']);
    $open = Task::factory()->create(['project_id' => $site->id, 'title' => 'Poser les caméras']);
    $done = Task::factory()->create(['project_id' => $site->id, 'title' => 'Tirer les câbles']);
    $done->forceFill(['status' => 'done'])->save();
    $notMine = Task::factory()->create(['project_id' => $site->id, 'title' => 'Programmer la centrale']);
    $elsewhere = Task::factory()->create(['project_id' => $noGps->id]);
    $open->assignees()->attach($tech);
    $done->assignees()->attach($tech);
    $elsewhere->assignees()->attach($tech);
    $notMine->assignees()->attach($other);
    Provider::factory()->create(['latitude' => 14.7, 'longitude' => -17.45]);

    Sanctum::actingAs($tech);
    $places = $this->getJson('/api/v1/nearby-places')->assertOk()->json('data');

    expect($places)->toHaveCount(2)
        ->and($places[0])->toMatchArray(['key' => "project-{$site->id}", 'type' => 'project', 'name' => 'Siège Soleya', 'latitude' => 14.6937, 'count' => 1])
        ->and($places[0]['items'][0])->toMatchArray(['kind' => 'task', 'id' => $open->id, 'title' => 'Poser les caméras'])
        // Chantier sans position : renvoyé pour proposer de l'enregistrer
        ->and($places[1]['latitude'])->toBeNull();
    expect(json_encode($places))->not->toContain('unit_cost')->not->toContain('total');
});

it('donne au comptable les fournisseurs avec des commandes en cours et le stock bas, sans prix', function () {
    $accountant = userWithRole('accountant');
    Sanctum::actingAs($accountant);
    $provider = Provider::factory()->create(['name' => 'Électro Dakar', 'latitude' => 14.71, 'longitude' => -17.46]);
    $idle = Provider::factory()->create(['name' => 'Fournisseur sans achat', 'latitude' => 14.72, 'longitude' => -17.47]);
    Article::factory()->inStock(1, 4)->create(['provider_id' => $provider->id, 'designation' => 'Détecteur optique', 'unit_cost' => 12000]);
    Article::factory()->inStock(30, 4)->create(['provider_id' => $provider->id]);
    $purchase = $this->postJson('/api/v1/purchases', [
        'provider_id' => $provider->id, 'title' => 'Réassort détection',
        'lines' => [['designation' => 'Sirène', 'quantity' => 2, 'unit_cost' => 25000], ['designation' => 'Câble', 'quantity' => 1, 'unit_cost' => 9000]],
    ])->assertCreated()->json('data');

    $places = $this->getJson('/api/v1/nearby-places')->assertOk()->json('data');

    expect($places)->toHaveCount(1)
        ->and($places[0])->toMatchArray(['key' => "provider-{$provider->id}", 'type' => 'provider', 'count' => 2])
        ->and($places[0]['items'][0])->toMatchArray(['kind' => 'purchase', 'id' => $purchase['id']])
        ->and($places[0]['items'][0]['detail'])->toBe('Brouillon · 2 articles')
        ->and($places[0]['items'][1])->toMatchArray(['kind' => 'article', 'title' => 'Détecteur optique']);
    expect(json_encode($places))->not->toContain('12000')->not->toContain('25000');
    expect(collect($places)->pluck('id'))->not->toContain($idle->id);
});
