<?php

use App\Models\Contact;
use App\Models\Project;
use App\Models\Task;
use Laravel\Sanctum\Sanctum;

it('lit en une fois les commentaires des fiches visibles, et seulement ceux-là', function () {
    $manager = userWithRole('manager');
    $tech = userWithRole('technician');
    $mine = Task::factory()->create(['title' => 'Pose caméras']);
    $mine->assignees()->attach($tech->id);
    $other = Task::factory()->create(['title' => 'Autre équipe']);

    Sanctum::actingAs($manager);
    foreach ([$mine, $other] as $task) {
        $this->postJson("/api/v1/tasks/{$task->id}/comments", ['body' => "Note sur {$task->title}"])->assertCreated();
    }
    $gone = $this->postJson("/api/v1/tasks/{$mine->id}/comments", ['body' => 'Effacé'])->json('data');
    $this->deleteJson("/api/v1/comments/{$gone['id']}")->assertOk();

    $this->getJson('/api/v1/comments/all?type=tasks')->assertOk()->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.last_page', 1)->assertJsonPath('data.0.record_id', $mine->id)
        ->assertJsonPath('data.0.author.id', $manager->id)->assertJsonPath('data.0.can.update', true);

    Sanctum::actingAs($tech);
    $this->getJson('/api/v1/comments/all?type=tasks')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.record_id', $mine->id)->assertJsonPath('data.0.can.update', false);
    // Un technicien ne voit pas les achats ; type inconnu refusé
    $this->getJson('/api/v1/comments/all?type=purchases')->assertForbidden();
    $this->getJson('/api/v1/comments/all?type=quotes')->assertUnprocessable();
});

it('lit en une fois les contacts liés aux projets visibles', function () {
    $manager = userWithRole('manager');
    $pm = userWithRole('project_manager');
    $project = Project::factory()->create(['manager_id' => $pm->id]);
    $hidden = Project::factory()->create();
    $contact = Contact::factory()->create();

    Sanctum::actingAs($manager);
    foreach ([$project, $hidden] as $p) {
        $this->postJson("/api/v1/projects/{$p->id}/contacts", ['contact_id' => $contact->id, 'role' => 'Architecte'])->assertCreated();
    }
    $this->getJson('/api/v1/record-contacts/all?type=projects')->assertOk()->assertJsonCount(2, 'data');

    Sanctum::actingAs($pm);
    $this->getJson('/api/v1/record-contacts/all?type=projects')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.record_id', $project->id)->assertJsonPath('data.0.role', 'Architecte')->assertJsonPath('data.0.contact.id', $contact->id);

    Sanctum::actingAs(userWithRole('technician'));
    $this->getJson('/api/v1/record-contacts/all?type=quotes')->assertForbidden();
});
