<?php

use App\Models\Client;
use App\Models\Company;
use App\Models\Project;
use App\Support\QuotePdf;
use Laravel\Sanctum\Sanctum;

it('crée des sous-projets et bascule un projet existant en sous-projet', function () {
    Sanctum::actingAs(userWithRole('admin'));
    $integrator = Client::factory()->create(['name' => 'Intégrateur Nord']);
    $endClient = Client::factory()->create(['name' => 'Hôtel Teranga']);
    $parent = Project::factory()->create(['client_id' => $integrator->id, 'name' => 'Contrat cadre']);

    $sub = $this->postJson('/api/v1/projects', ['name' => 'Hôtel — vidéo', 'client_id' => $endClient->id, 'parent_id' => $parent->id, 'client_branding' => true])
        ->assertCreated()
        ->assertJsonPath('data.parent.name', 'Contrat cadre')
        ->assertJsonPath('data.parent.client.name', 'Intégrateur Nord')
        ->assertJsonPath('data.client_branding', true)
        ->json('data');

    // Un projet existant devient sous-projet, puis redevient un projet principal
    $other = Project::factory()->create(['client_id' => $integrator->id, 'name' => 'Agence Thiès']);
    $this->patchJson("/api/v1/projects/{$other->id}", ['parent_id' => $parent->id])->assertOk()->assertJsonPath('data.parent_id', $parent->id);

    $this->getJson("/api/v1/projects/{$parent->id}")->assertOk()
        ->assertJsonPath('data.children_count', 2)
        ->assertJsonCount(2, 'data.children');
    expect($this->getJson("/api/v1/projects?parent_id={$parent->id}")->json('data.*.name'))->toEqualCanonicalizing(['Hôtel — vidéo', 'Agence Thiès'])
        ->and($this->getJson('/api/v1/projects?top_level=1')->json('data.*.id'))->not->toContain($sub['id']);

    // Liste : les sous-projets sous leur parent
    $list = collect($this->getJson('/api/v1/projects?top_level=1&include=children&per_page=100')->json('data'))->keyBy('id');
    expect($list->has($sub['id']))->toBeFalse()
        ->and(collect($list[$parent->id]['children'])->pluck('name')->all())->toBe(['Agence Thiès', 'Hôtel — vidéo'])
        ->and(collect($list[$parent->id]['children'])->firstWhere('name', 'Hôtel — vidéo')['client']['name'])->toBe('Hôtel Teranga');

    $this->patchJson("/api/v1/projects/{$other->id}", ['parent_id' => null])->assertOk()->assertJsonPath('data.parent_id', null);
});

it('garde un seul niveau de sous-projets', function () {
    Sanctum::actingAs(userWithRole('admin'));
    $parent = Project::factory()->create();
    $sub = Project::factory()->create(['parent_id' => $parent->id]);
    $other = Project::factory()->create();

    // Pas de sous-projet d'un sous-projet
    $this->patchJson("/api/v1/projects/{$other->id}", ['parent_id' => $sub->id])->assertJsonValidationErrors('parent_id');
    // Pas de projet qui a des sous-projets sous un autre
    $this->patchJson("/api/v1/projects/{$parent->id}", ['parent_id' => $other->id])->assertJsonValidationErrors('parent_id');
    // Pas lui-même
    $this->patchJson("/api/v1/projects/{$other->id}", ['parent_id' => $other->id])->assertJsonValidationErrors('parent_id');
});

it('met les documents d\'un sous-projet au nom du client du projet parent', function () {
    $company = Company::current();
    $company->forceFill(['name' => 'Société Témoin', 'ninea' => '0099887'])->save();
    $integrator = Client::factory()->create(['name' => 'Intégrateur Nord', 'address' => 'Saint-Louis', 'logo_path' => 'clients/logo.png']);
    $integrator->phones()->create(['number' => '+221 33 000 00 00']);
    $integrator->emails()->create(['address' => 'contact@integrateur.test']);
    $parent = Project::factory()->create(['client_id' => $integrator->id]);
    $sub = Project::factory()->create(['parent_id' => $parent->id, 'client_branding' => true, 'name' => 'Hôtel — vidéo']);

    $issuer = QuotePdf::issuer($sub);
    expect($issuer->exists)->toBeFalse()
        ->and($issuer->name)->toBe('Intégrateur Nord')
        ->and($issuer->address)->toBe('Saint-Louis')
        ->and($issuer->phone)->toBe('+221 33 000 00 00')
        ->and($issuer->email)->toBe('contact@integrateur.test')
        ->and($issuer->logo_path)->toBe('clients/logo.png')
        ->and($issuer->ninea)->toBeNull()
        ->and($issuer->signature_path)->toBeNull();

    // Sans le réglage, ou pour un projet principal : l'entreprise
    expect(QuotePdf::issuer($sub->replicate()->forceFill(['client_branding' => false]))->name)->toBe('Société Témoin')
        ->and(QuotePdf::issuer($parent)->name)->toBe('Société Témoin')
        ->and(QuotePdf::issuer(null)->name)->toBe('Société Témoin');

    // En-tête et pied de page : le client, jamais les mentions ni la banque de l'entreprise
    $html = view('pdf.partials.header_footer', ['company' => $issuer, 'logo' => null, 'branded' => true, 'bank' => (object) ['bank_name' => 'Banque Témoin', 'account_number' => '123', 'iban' => null, 'bic' => null]])->render();
    expect($html)->toContain('Intégrateur Nord')->not->toContain('Société Témoin')->not->toContain('0099887')->not->toContain('Banque Témoin');

    Sanctum::actingAs(userWithRole('admin'));
    $pdf = $this->get("/api/v1/projects/{$sub->id}/synoptic")->assertOk();
    expect(substr($pdf->getContent(), 0, 4))->toBe('%PDF');
});
