<?php

use App\Models\Intern;
use App\Models\Journal;
use App\Models\Project;
use App\Models\Task;
use Laravel\Sanctum\Sanctum;

it('gère les stagiaires : fiche réservée aux gestionnaires, année du stage, durée', function () {
    Sanctum::actingAs(userWithRole('technician'));
    $this->getJson('/api/v1/interns')->assertForbidden();
    Sanctum::actingAs(userWithRole('sales'));
    $this->getJson('/api/v1/interns')->assertForbidden();

    Sanctum::actingAs(userWithRole('admin'));
    $id = $this->postJson('/api/v1/interns', ['firstname' => 'Awa', 'lastname' => 'Ndiaye', 'start_date' => '2026-01-05', 'end_date' => '2026-03-14'])
        ->assertCreated()
        ->assertJsonPath('data.year', 2026)
        ->assertJsonPath('data.duration', '2 mois et 10 jours')
        ->json('data.id');
    $this->postJson('/api/v1/interns', ['firstname' => 'X', 'lastname' => 'Y', 'start_date' => '2026-05-01', 'end_date' => '2026-04-01'])
        ->assertStatus(422)->assertJsonValidationErrors('end_date');

    // Le chef de projet consulte et complète, sans créer ni supprimer
    Sanctum::actingAs(userWithRole('project_manager'));
    $this->postJson('/api/v1/interns', ['firstname' => 'A', 'lastname' => 'B', 'start_date' => '2026-01-01', 'end_date' => '2026-02-01'])->assertForbidden();
    $this->patchJson("/api/v1/interns/{$id}", ['year' => 2025, 'end_date' => '2026-04-04'])->assertOk()
        ->assertJsonPath('data.year', 2025)->assertJsonPath('data.duration', '3 mois');
    $this->deleteJson("/api/v1/interns/{$id}")->assertForbidden();

    expect(Intern::durationLabel(now()->setDate(2026, 6, 1), now()->setDate(2026, 6, 30)))->toBe('1 mois')
        ->and(Intern::durationLabel(now()->setDate(2026, 6, 1), now()->setDate(2026, 6, 1)))->toBe('1 jour')
        ->and(Intern::durationLabel(now()->setDate(2026, 6, 1), now()->setDate(2026, 7, 15)))->toBe('1 mois et 15 jours')
        ->and(Intern::durationLabel(now()->setDate(2026, 2, 10), now()->setDate(2026, 3, 1)))->toBe('20 jours');
});

it('filtre par année et par état (à venir, en cours, terminé)', function () {
    Sanctum::actingAs(userWithRole('admin'));
    Intern::create(['firstname' => 'A', 'lastname' => 'Passé', 'year' => 2025, 'start_date' => today()->subMonths(6), 'end_date' => today()->subMonths(3)]);
    Intern::create(['firstname' => 'B', 'lastname' => 'Présent', 'year' => 2026, 'start_date' => today()->subWeek(), 'end_date' => today()->addMonth()]);
    Intern::create(['firstname' => 'C', 'lastname' => 'Futur', 'year' => 2026, 'start_date' => today()->addWeek(), 'end_date' => today()->addMonths(2)]);

    $this->getJson('/api/v1/interns?status=current')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.lastname', 'Présent')->assertJsonPath('data.0.status.label', 'En cours');
    $this->getJson('/api/v1/interns?status=upcoming')->assertJsonPath('data.0.lastname', 'Futur');
    $this->getJson('/api/v1/interns?status=done')->assertJsonPath('data.0.lastname', 'Passé');
    $this->getJson('/api/v1/interns?year=2026')->assertJsonCount(2, 'data')->assertJsonPath('meta.years', [2026, 2025]);
});

it('rassemble les activités du stage : notées, journaux où il intervient, tâches de son compte', function () {
    $admin = userWithRole('admin');
    $account = userWithRole('technician');
    Sanctum::actingAs($admin);
    $intern = Intern::create(['firstname' => 'Awa', 'lastname' => 'Ndiaye', 'year' => 2026, 'start_date' => '2026-01-05', 'end_date' => '2026-03-31', 'user_id' => $account->id]);
    $p1 = Project::factory()->create(['name' => 'Siège CBAO']);
    $p2 = Project::factory()->create(['name' => 'Agence Thiès']);

    $this->postJson("/api/v1/interns/{$intern->id}/activities", ['date' => '2026-01-10', 'title' => 'Formation sécurité', 'project_id' => $p1->id])->assertCreated();
    $this->postJson("/api/v1/interns/{$intern->id}/activities", ['date' => '2026-04-10', 'title' => 'Hors période'])->assertStatus(422)->assertJsonValidationErrors('date');

    // Intervenant saisi par son nom (dans un sens ou dans l'autre), ou par son compte
    Journal::factory()->create(['title' => 'Pose caméras', 'date' => '2026-02-02', 'project_id' => $p2->id])->participants()->create(['name' => ' ndiaye awa ']);
    Journal::factory()->create(['title' => 'Maintenance', 'date' => '2026-02-20'])->participants()->create(['user_id' => $account->id]);
    Journal::factory()->create(['title' => 'Avant le stage', 'date' => '2025-12-20'])->participants()->create(['name' => 'Awa Ndiaye']);
    Journal::factory()->create(['title' => 'Autre personne', 'date' => '2026-02-02'])->participants()->create(['name' => 'Moussa Diop']);
    $task = Task::factory()->create(['title' => 'Câblage baie', 'starts_at' => '2026-03-02 08:00:00', 'project_id' => $p2->id]);
    $task->assignees()->attach($account->id);
    Task::factory()->create(['title' => 'Pas à lui', 'starts_at' => '2026-03-02 08:00:00']);

    $data = $this->getJson("/api/v1/interns/{$intern->id}/activities")->assertOk()->json('data');
    expect(collect($data['manual'])->pluck('title')->all())->toBe(['Formation sécurité'])
        ->and(collect($data['journals'])->pluck('title')->all())->toBe(['Pose caméras', 'Maintenance'])
        ->and(collect($data['tasks'])->pluck('title')->all())->toBe(['Câblage baie'])
        ->and(collect($data['projects'])->pluck('name')->all())->toBe(['Agence Thiès', 'Siège CBAO']);

    expect(substr($this->get("/api/v1/interns/{$intern->id}/pdf")->assertOk()->getContent(), 0, 4))->toBe('%PDF')
        ->and(substr($this->get("/api/v1/interns/{$intern->id}/pdf?type=certificate")->assertOk()->getContent(), 0, 4))->toBe('%PDF');
});

it('rédige l\'attestation avec les dates et la durée du stage', function () {
    $intern = Intern::create(['firstname' => 'Awa', 'lastname' => 'Ndiaye', 'year' => 2026, 'start_date' => '2026-01-05', 'end_date' => '2026-04-04']);
    $company = \App\Models\Company::current();
    $company->forceFill(['name' => 'Yonkou SARL', 'city' => 'Dakar'])->save();

    $html = view('pdf.intern_certificate', ['company' => $company->refresh(), 'currency' => 'XOF', 'logo' => null, 'intern' => $intern, 'signature' => null, 'stamp' => null])->render();
    expect($html)->toContain('Awa NDIAYE')->toContain('05/01/2026')->toContain('04/04/2026')->toContain('3 mois')
        ->toContain('Yonkou SARL')->toContain('Fait à Dakar');
});
