<?php

use App\Models\Project;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

it("n'enregistre qu'une fois une création renvoyée par le téléphone", function () {
    $pm = userWithRole('project_manager');
    $project = Project::factory()->create(['manager_id' => $pm->id]);
    Sanctum::actingAs($pm);
    $url = "/api/v1/projects/{$project->id}/buildings";
    $uuid = (string) Str::uuid();

    $this->postJson($url, ['name' => 'Bâtiment A', 'client_uuid' => $uuid])->assertOk()->assertJsonCount(1, 'data.buildings');
    $this->postJson($url, ['name' => 'Bâtiment A', 'client_uuid' => $uuid])->assertOk()->assertJsonPath('data', null);
    expect($project->buildings()->count())->toBe(1);

    // Autre action, ou site web sans client_uuid : enregistrée normalement
    $this->postJson($url, ['name' => 'Bâtiment A', 'client_uuid' => (string) Str::uuid()])->assertOk();
    $this->postJson($url, ['name' => 'Bâtiment A'])->assertOk();
    expect($project->buildings()->count())->toBe(3);
});

it('laisse corriger puis renvoyer une création refusée', function () {
    $pm = userWithRole('project_manager');
    $project = Project::factory()->create(['manager_id' => $pm->id]);
    Sanctum::actingAs($pm);
    $uuid = (string) Str::uuid();

    $this->postJson("/api/v1/projects/{$project->id}/sheets", ['title' => '', 'client_uuid' => $uuid])->assertStatus(422);
    $this->postJson("/api/v1/projects/{$project->id}/sheets", ['title' => 'Zones', 'client_uuid' => $uuid])->assertCreated();
    expect($project->sheets()->count())->toBe(1);
});

it('demande de réessayer si le premier envoi est encore en cours', function () {
    $pm = userWithRole('project_manager');
    $project = Project::factory()->create(['manager_id' => $pm->id]);
    Sanctum::actingAs($pm);
    $uuid = (string) Str::uuid();
    $path = "api/v1/projects/{$project->id}/quantities";
    Cache::put('replay:'.sha1("{$pm->id}|{$path}|{$uuid}"), 'running', 60);

    $this->postJson("/{$path}", ['name' => 'Métré', 'client_uuid' => $uuid])->assertStatus(503);
    expect($project->quantities()->count())->toBe(0);
});
