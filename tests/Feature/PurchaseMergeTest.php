<?php

use App\Models\Article;
use App\Models\Provider;
use App\Models\Purchase;
use Laravel\Sanctum\Sanctum;

it('fusionne des brouillons du même fournisseur : lignes additionnées ou reprises, notes et remarques suivent', function () {
    Sanctum::actingAs(userWithRole('accountant'));
    $provider = Provider::factory()->create();
    $camera = Article::factory()->create(['designation' => 'Caméra', 'unit_cost' => 40000]);
    $nvr = Article::factory()->create(['designation' => 'NVR', 'unit_cost' => 150000]);

    $target = $this->postJson('/api/v1/purchases', ['provider_id' => $provider->id, 'title' => 'Réassort', 'lines' => [['article_id' => $camera->id, 'quantity' => 2]]])->json('data');
    $other = $this->postJson('/api/v1/purchases', ['provider_id' => $provider->id, 'notes' => 'Livrer au dépôt', 'lines' => [
        ['article_id' => $camera->id, 'quantity' => 3],
        ['article_id' => $nvr->id, 'quantity' => 1],
        ['designation' => 'Transport', 'quantity' => 1, 'unit_cost' => 10000],
    ]])->json('data');
    $this->postJson("/api/v1/purchases/{$other['id']}/notes", ['body' => 'Devis du fournisseur reçu'])->assertCreated();

    $merged = $this->postJson("/api/v1/purchases/{$target['id']}/merge", ['ids' => [$other['id']]])->assertOk()->json('data');

    expect(collect($merged['lines'])->map(fn ($l) => [$l['designation'], $l['quantity']])->all())
        ->toEqual([['Caméra', 5], ['NVR', 1], ['Transport', 1]])
        ->and($merged['subtotal'])->toBe(5 * 40000 + 150000 + 10000)
        ->and($merged['title'])->toBe('Réassort')
        ->and($merged['notes'])->toBe("{$other['number']} : Livrer au dépôt");
    expect(Purchase::find($other['id']))->toBeNull()
        ->and(Purchase::withTrashed()->find($other['id'])->trashed())->toBeTrue();
    $this->getJson("/api/v1/purchases/{$target['id']}/notes")->assertJsonPath('data.0.body', 'Devis du fournisseur reçu');
});

it('refuse un autre fournisseur, un achat déjà commandé et l\'achat lui-même', function () {
    Sanctum::actingAs(userWithRole('accountant'));
    $provider = Provider::factory()->create();
    $line = [['designation' => 'Câble', 'quantity' => 1, 'unit_cost' => 100]];
    $target = $this->postJson('/api/v1/purchases', ['provider_id' => $provider->id, 'lines' => $line])->json('data.id');
    $elsewhere = $this->postJson('/api/v1/purchases', ['provider_id' => Provider::factory()->create()->id, 'lines' => $line])->json('data.id');
    $ordered = $this->postJson('/api/v1/purchases', ['provider_id' => $provider->id, 'lines' => $line])->json('data.id');
    $this->postJson("/api/v1/purchases/{$ordered}/order")->assertOk();

    $this->postJson("/api/v1/purchases/{$target}/merge", ['ids' => [$elsewhere]])->assertStatus(422);
    $this->postJson("/api/v1/purchases/{$target}/merge", ['ids' => [$ordered]])->assertStatus(422);
    $this->postJson("/api/v1/purchases/{$target}/merge", ['ids' => [$target]])->assertJsonValidationErrors('ids.0');
    $this->postJson("/api/v1/purchases/{$ordered}/merge", ['ids' => [$target]])->assertStatus(422);
    expect(Purchase::count())->toBe(3);
});

it('ne laisse pas le magasinier fusionner', function () {
    Sanctum::actingAs(userWithRole('accountant'));
    $provider = Provider::factory()->create();
    [$a, $b] = [
        $this->postJson('/api/v1/purchases', ['provider_id' => $provider->id])->json('data.id'),
        $this->postJson('/api/v1/purchases', ['provider_id' => $provider->id])->json('data.id'),
    ];

    Sanctum::actingAs(userWithRole('storekeeper'));
    $this->postJson("/api/v1/purchases/{$a}/merge", ['ids' => [$b]])->assertForbidden();
});
