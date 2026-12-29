<?php

use App\Models\Plan;
use App\Models\Project;
use App\Models\Task;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    Storage::fake('local');
    Storage::fake('public');
});

/** Projet DashCAD minimal avec une caméra liée à l'équipement `$equipmentId`. */
function cadDoc(?int $equipmentId = null, float $x = 2): string
{
    return json_encode(['version' => 2, 'data' => [['t' => 5, 'p' => [$x, 2, 45, 75, 3], 'layer' => 2, 'attrs' => $equipmentId ? ['equipment' => (string) $equipmentId, 'tag' => 'CAM-01'] : []]], 'unitName' => 'm']);
}

const JPEG_1PX = 'data:image/jpeg;base64,/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=';

it('crée, ouvre et enregistre un plan DashCAD, avec ses repères liés aux équipements', function () {
    $pm = userWithRole('project_manager');
    $project = Project::factory()->create(['manager_id' => $pm->id]);
    Sanctum::actingAs($pm);
    $systemId = $this->postJson("/api/v1/projects/{$project->id}/installed-systems", ['name' => 'Vidéo'])->json('data.systems.0.id');
    $cameraId = $this->postJson("/api/v1/installed-systems/{$systemId}/equipment", ['name' => 'Caméra entrée'])->json('data.systems.0.equipment.0.id');

    $plan = $this->postJson("/api/v1/projects/{$project->id}/plans/cad", ['name' => 'RDC'])
        ->assertCreated()->assertJsonPath('data.kind', 'cad')->assertJsonPath('data.revision', 1)->json('data');
    $opened = $this->getJson("/api/v1/plans/{$plan['id']}/cad")->assertOk()->json('data');
    expect(json_decode($opened['doc'], true)['data'])->toBe([])->and($opened['revision'])->toBe(1);

    $saved = $this->putJson("/api/v1/plans/{$plan['id']}/cad", [
        'doc' => cadDoc($cameraId), 'base_revision' => 1, 'name' => 'RDC bureaux', 'render' => JPEG_1PX, 'render_width' => 1, 'render_height' => 1,
        'markers' => [['equipment_id' => $cameraId, 'label' => 'CAM-01', 'x' => 0.3, 'y' => 0.6], ['equipment_id' => 999999, 'x' => 0.1, 'y' => 0.1]],
    ])->assertOk()->assertJsonPath('meta.conflict', false)->json('data');
    expect($saved)->toMatchArray(['name' => 'RDC bureaux', 'revision' => 2])
        ->and($saved['markers'])->toHaveCount(1)
        ->and($saved['markers'][0])->toMatchArray(['equipment_id' => $cameraId, 'label' => 'CAM-01', 'x' => 0.3])
        ->and($saved['renders'][0]['page'])->toBe(1);
    expect(Storage::disk('local')->get(Plan::find($plan['id'])->path))->toBe(cadDoc($cameraId));

    // Symbole délié : le repère disparaît
    $this->putJson("/api/v1/plans/{$plan['id']}/cad", ['doc' => cadDoc(), 'base_revision' => 2, 'markers' => []])->assertOk()->assertJsonCount(0, 'data.markers');

    // Les repères d'un plan DashCAD ne se posent pas à la main
    $this->postJson("/api/v1/plans/{$plan['id']}/markers", ['x' => 0.5, 'y' => 0.5])->assertStatus(422);
    $this->get("/api/v1/plans/{$plan['id']}/file")->assertOk()->assertHeader('content-type', Plan::CAD_MIME);
});

it('ne laisse pas écraser un plan modifié ailleurs, et garde une copie pour le mobile', function () {
    $pm = userWithRole('project_manager');
    $project = Project::factory()->create(['manager_id' => $pm->id]);
    Sanctum::actingAs($pm);
    $plan = $this->postJson("/api/v1/projects/{$project->id}/plans/cad", ['name' => 'R+1'])->json('data');
    $this->putJson("/api/v1/plans/{$plan['id']}/cad", ['doc' => cadDoc(null, 1), 'base_revision' => 1])->assertOk()->assertJsonPath('data.revision', 2);

    // Ouvert à la révision 1 ailleurs : refusé, la révision actuelle est donnée
    $this->putJson("/api/v1/plans/{$plan['id']}/cad", ['doc' => cadDoc(null, 3), 'base_revision' => 1])
        ->assertStatus(409)->assertJsonPath('revision', 2);

    // Mobile : enregistré comme un nouveau plan, l'original ne change pas
    $copy = $this->putJson("/api/v1/plans/{$plan['id']}/cad", ['doc' => cadDoc(null, 3), 'base_revision' => 1, 'on_conflict' => 'copy'])
        ->assertOk()->assertJsonPath('meta.copied', true)->json('data');
    expect($copy['id'])->not->toBe($plan['id'])->and($copy['name'])->toStartWith('R+1 (copie du ')
        ->and(Storage::disk('local')->get(Plan::find($plan['id'])->path))->toBe(cadDoc(null, 1))
        ->and(Storage::disk('local')->get(Plan::find($copy['id'])->path))->toBe(cadDoc(null, 3));

    // Écraser en connaissance de cause
    $this->putJson("/api/v1/plans/{$plan['id']}/cad", ['doc' => cadDoc(null, 4), 'base_revision' => 1, 'on_conflict' => 'overwrite'])
        ->assertOk()->assertJsonPath('data.revision', 3);

    // Projet illisible refusé
    $this->putJson("/api/v1/plans/{$plan['id']}/cad", ['doc' => '{"pas":"dashcad"}', 'base_revision' => 3])->assertStatus(422);
});

it('réserve l\'enregistrement aux comptes qui modifient le chantier ; le technicien lit le plan', function () {
    $pm = userWithRole('project_manager');
    $tech = userWithRole('technician');
    $project = Project::factory()->create(['manager_id' => $pm->id]);
    Task::factory()->create(['project_id' => $project->id])->assignees()->attach($tech->id);
    Sanctum::actingAs($pm);
    $plan = $this->postJson("/api/v1/projects/{$project->id}/plans/cad", ['name' => 'RDC', 'client_uuid' => '9d7e1a52-3c11-4b7e-9a4b-1f0e3c2d4a5b'])->json('data');
    // Même client_uuid : pas de doublon
    $this->postJson("/api/v1/projects/{$project->id}/plans/cad", ['name' => 'RDC', 'client_uuid' => '9d7e1a52-3c11-4b7e-9a4b-1f0e3c2d4a5b'])->assertOk()->assertJsonPath('data.id', $plan['id']);
    expect($project->plans()->count())->toBe(1);

    Sanctum::actingAs($tech);
    $this->getJson("/api/v1/plans/{$plan['id']}/cad")->assertOk();
    $this->postJson("/api/v1/projects/{$project->id}/plans/cad", ['name' => 'Autre'])->assertForbidden();
});
