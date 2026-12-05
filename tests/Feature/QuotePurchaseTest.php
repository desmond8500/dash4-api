<?php

use App\Models\Article;
use App\Models\Client;
use App\Models\Project;
use App\Models\Provider;
use App\Models\Purchase;
use App\Models\Quote;
use Laravel\Sanctum\Sanctum;

/** Devis accepté avec une caméra liée au stock, du câble et un forfait ; renvoie [devis, [id caméra, id câble, id forfait]]. */
function quoteToOrder(): array
{
    Sanctum::actingAs(userWithRole('sales'));
    $camera = Article::factory()->create(['designation' => 'Caméra dôme', 'reference' => null, 'unit' => 'u', 'unit_cost' => 42000]);
    $project = Project::factory()->create(['client_id' => Client::factory()->create()->id]);
    $quote = newQuote(['client_id' => $project->client_id, 'project_id' => $project->id]);
    $section = $quote['sections'][0]['id'];
    addLine($section, ['designation' => 'Dôme couloir', 'article_id' => $camera->id, 'quantity' => 4, 'unit_cost' => 40000, 'coefficient' => 1.3]);
    addLine($section, ['designation' => 'Câble UTP', 'unit' => 'm', 'quantity' => 150, 'unit_cost' => 300, 'coefficient' => 1.5, 'category' => 'cable']);
    $quote = addLine($section, ['designation' => 'Installation', 'quantity' => 1, 'unit_cost' => 100000, 'category' => 'service']);
    Quote::find($quote['id'])->forceFill(['status' => 'accepted'])->save();

    return [$quote, array_column($quote['sections'][0]['lines'], 'id')];
}

it("commande des articles d'un devis accepté dans un nouvel achat, rattaché au projet du devis", function () {
    [$quote, [$camera, $cable]] = quoteToOrder();
    $provider = Provider::factory()->create();
    Sanctum::actingAs(userWithRole('accountant'));

    $purchase = $this->postJson("/api/v1/quotes/{$quote['id']}/purchases", [
        'provider_id' => $provider->id,
        'lines' => [['quote_line_id' => $camera, 'quantity' => 4], ['quote_line_id' => $cable, 'quantity' => 100]],
    ])->assertCreated()->json('data');

    expect($purchase['status']['value'])->toBe('draft')
        ->and($purchase['project_id'])->toBe($quote['project_id'])
        ->and($purchase['title'])->toBe("Devis {$quote['number']} — {$quote['title']}")
        ->and($purchase['quotes'])->toBe([['id' => $quote['id'], 'number' => $quote['number'], 'title' => $quote['title']]])
        // Prix d'achat : le coût de l'article du stock, sinon le coût de la ligne
        ->and($purchase['lines'][0])->toMatchArray(['designation' => 'Dôme couloir', 'quantity' => 4, 'unit_cost' => 42000, 'quote_line_id' => $camera])
        ->and($purchase['lines'][0]['article_id'])->not->toBeNull()
        ->and($purchase['lines'][1])->toMatchArray(['designation' => 'Câble UTP', 'unit' => 'm', 'quantity' => 100, 'unit_cost' => 300, 'article_id' => null]);

    $summary = $this->getJson("/api/v1/quotes/{$quote['id']}/purchases")->assertOk()->json('data');
    expect($summary['ordered'])->toEqual([(string) $camera => 4, (string) $cable => 100])
        ->and($summary['purchases'][0])->toMatchArray(['id' => $purchase['id'], 'can_edit' => true]);
});

it("ajoute à un achat en brouillon existant et cumule une ligne déjà commandée", function () {
    [$quote, [, $cable]] = quoteToOrder();
    Sanctum::actingAs(userWithRole('accountant'));
    $purchase = $this->postJson('/api/v1/purchases', ['provider_id' => Provider::factory()->create()->id])->json('data');

    $this->postJson("/api/v1/quotes/{$quote['id']}/purchases", ['purchase_id' => $purchase['id'], 'lines' => [['quote_line_id' => $cable, 'quantity' => 100]]])->assertOk();
    $lines = $this->postJson("/api/v1/quotes/{$quote['id']}/purchases", ['purchase_id' => $purchase['id'], 'lines' => [['quote_line_id' => $cable, 'quantity' => 50]]])
        ->assertOk()->json('data.lines');

    expect($lines)->toHaveCount(1)->and($lines[0]['quantity'])->toEqual(150);
});

it("refuse un achat déjà commandé et une ligne d'un autre devis ; les achats annulés ne comptent plus", function () {
    [$quote, [$camera]] = quoteToOrder();
    [$other, [$otherLine]] = quoteToOrder();
    Sanctum::actingAs(userWithRole('accountant'));
    $provider = Provider::factory()->create();

    $this->postJson("/api/v1/quotes/{$quote['id']}/purchases", ['provider_id' => $provider->id, 'lines' => [['quote_line_id' => $otherLine, 'quantity' => 1]]])
        ->assertJsonValidationErrors('lines.0.quote_line_id');

    $id = $this->postJson("/api/v1/quotes/{$quote['id']}/purchases", ['provider_id' => $provider->id, 'lines' => [['quote_line_id' => $camera, 'quantity' => 2]]])->json('data.id');
    $this->postJson("/api/v1/purchases/{$id}/order")->assertOk();
    $this->postJson("/api/v1/quotes/{$quote['id']}/purchases", ['purchase_id' => $id, 'lines' => [['quote_line_id' => $camera, 'quantity' => 1]]])->assertStatus(422);

    $this->postJson("/api/v1/purchases/{$id}/cancel")->assertOk();
    expect($this->getJson("/api/v1/quotes/{$quote['id']}/purchases")->json('data.ordered'))->toBe([]);
});

it("laisse le chef de projet préparer l'achat sans prix ; le technicien ne commande rien", function () {
    [$quote, [$camera]] = quoteToOrder();
    $chef = userWithRole('project_manager');
    Quote::find($quote['id'])->forceFill(['created_by' => $chef->id])->save();
    Project::find($quote['project_id'])->forceFill(['manager_id' => $chef->id])->save();
    Sanctum::actingAs($chef);

    $line = $this->postJson("/api/v1/quotes/{$quote['id']}/purchases", ['provider_id' => Provider::factory()->create()->id, 'lines' => [['quote_line_id' => $camera, 'quantity' => 4]]])
        ->assertCreated()->json('data.lines.0');
    expect($line)->not->toHaveKey('unit_cost');
    expect(Purchase::first()->lines()->first()->unit_cost)->toEqual(0);

    Sanctum::actingAs(userWithRole('technician'));
    $this->postJson("/api/v1/quotes/{$quote['id']}/purchases", ['provider_id' => Provider::factory()->create()->id, 'lines' => [['quote_line_id' => $camera, 'quantity' => 1]]])
        ->assertForbidden();
});

it('répartit les articles du devis par fournisseur, un achat en brouillon chacun, complété à la commande suivante', function () {
    Sanctum::actingAs(userWithRole('sales'));
    [$hik, $legrand] = Provider::factory()->count(2)->create();
    $camera = Article::factory()->create(['designation' => 'Caméra', 'provider_id' => $hik->id, 'unit_cost' => 40000]);
    $nvr = Article::factory()->create(['designation' => 'NVR', 'provider_id' => $hik->id, 'unit_cost' => 150000]);
    $coffret = Article::factory()->create(['designation' => 'Coffret', 'provider_id' => $legrand->id]);
    $orphan = Article::factory()->create(['designation' => 'Support', 'provider_id' => null]);
    $project = Project::factory()->create(['client_id' => Client::factory()->create()->id]);
    $quote = newQuote(['client_id' => $project->client_id, 'project_id' => $project->id]);
    $section = $quote['sections'][0]['id'];
    foreach ([$camera, $nvr, $coffret, $orphan] as $article) {
        addLine($section, ['designation' => $article->designation, 'article_id' => $article->id, 'quantity' => 2]);
    }
    addLine($section, ['designation' => 'Câble', 'quantity' => 100, 'category' => 'cable']);
    $quote = addLine($section, ['designation' => 'Pose', 'quantity' => 1, 'category' => 'service']);
    $ids = array_column($quote['sections'][0]['lines'], 'id', 'designation');
    Quote::find($quote['id'])->forceFill(['status' => 'accepted'])->save();
    Sanctum::actingAs(userWithRole('accountant'));

    // Fournisseur de chaque ligne, ce qui manque sinon ; pas de forfait
    $providers = $this->getJson("/api/v1/quotes/{$quote['id']}/purchases")->json('data.providers');
    expect($providers)->toHaveCount(5)
        ->and($providers[$ids['Caméra']]['provider']['id'])->toBe($hik->id)
        ->and($providers[$ids['Support']])->toBe(['provider' => null, 'missing' => 'no_provider'])
        ->and($providers[$ids['Câble']])->toBe(['provider' => null, 'missing' => 'no_article']);

    // Lignes sans fournisseur ou forfaits : refusés
    $this->postJson("/api/v1/quotes/{$quote['id']}/purchases", ['lines' => [['quote_line_id' => $ids['Support'], 'quantity' => 2], ['quote_line_id' => $ids['Pose'], 'quantity' => 1]]])
        ->assertStatus(422)->assertJsonPath('message', 'Sans fournisseur ou forfait, à retirer : Support ; Pose.');

    $res = $this->postJson("/api/v1/quotes/{$quote['id']}/purchases", ['lines' => [
        ['quote_line_id' => $ids['Caméra'], 'quantity' => 2], ['quote_line_id' => $ids['NVR'], 'quantity' => 1], ['quote_line_id' => $ids['Coffret'], 'quantity' => 2],
    ]])->assertCreated()->assertJsonPath('meta.created', 2)->json('data');
    expect(collect($res)->pluck('provider_id')->sort()->values()->all())->toBe(collect([$hik->id, $legrand->id])->sort()->values()->all())
        ->and(collect($res)->firstWhere('provider_id', $hik->id)['lines'])->toHaveCount(2);

    // Deuxième commande : le brouillon du même fournisseur est complété, pas de nouvel achat
    $this->postJson("/api/v1/quotes/{$quote['id']}/purchases", ['lines' => [['quote_line_id' => $ids['NVR'], 'quantity' => 1]]])
        ->assertOk()->assertJsonPath('meta.created', 0);
    expect(Purchase::count())->toBe(2)
        ->and((float) Purchase::where('provider_id', $hik->id)->first()->lines()->where('quote_line_id', $ids['NVR'])->value('quantity'))->toBe(2.0);
});
