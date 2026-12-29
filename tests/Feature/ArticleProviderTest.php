<?php

use App\Models\Article;
use App\Models\ArticleProvider;
use App\Models\Provider;
use Laravel\Sanctum\Sanctum;

/** Article créé par l'API (son fournisseur principal a alors son offre). */
function articleWithProvider(Provider $provider, float $cost = 40000): array
{
    return test()->postJson('/api/v1/articles', ['designation' => 'Caméra dôme 4 MP', 'reference' => 'DS-2CD', 'provider_id' => $provider->id, 'unit_cost' => $cost, 'coefficient' => 1.5])
        ->assertCreated()->json('data');
}

it('crée l\'offre du fournisseur principal avec l\'article et range les offres du moins cher au plus cher', function () {
    Sanctum::actingAs(userWithRole('manager'));
    [$main, $cheap, $dear] = Provider::factory()->count(3)->create();
    $article = articleWithProvider($main);

    $this->postJson("/api/v1/articles/{$article['id']}/providers", ['provider_id' => $dear->id, 'unit_cost' => 45000, 'provider_reference' => 'X-45', 'lead_time_days' => 10])->assertCreated()
        ->assertJsonPath('data.is_preferred', false)->assertJsonPath('data.price_updated_at', now()->toDateString());
    $this->postJson("/api/v1/articles/{$article['id']}/providers", ['provider_id' => $cheap->id, 'unit_cost' => 38000])->assertCreated();
    $this->postJson("/api/v1/articles/{$article['id']}/providers", ['provider_id' => $cheap->id])->assertStatus(422)
        ->assertJsonPath('message', 'Ce fournisseur est déjà dans la liste de cet article.');

    $offers = $this->getJson("/api/v1/articles/{$article['id']}/providers")->assertOk()->json('data');
    expect(array_column($offers, 'provider_id'))->toBe([$main->id, $cheap->id, $dear->id])
        ->and($offers[0])->toMatchArray(['is_preferred' => true, 'unit_cost' => 40000])
        ->and($this->getJson("/api/v1/articles/{$article['id']}")->json('data.providers_count'))->toBe(3);
});

it('fait suivre au coût de l\'article le prix de son fournisseur principal', function () {
    Sanctum::actingAs(userWithRole('manager'));
    [$main, $other] = Provider::factory()->count(2)->create();
    $article = articleWithProvider($main);
    $mainOffer = ArticleProvider::where(['article_id' => $article['id'], 'provider_id' => $main->id])->firstOrFail();
    $otherOffer = $this->postJson("/api/v1/articles/{$article['id']}/providers", ['provider_id' => $other->id, 'unit_cost' => 36000])->json('data');

    // Prix d'un autre fournisseur : le coût ne bouge pas
    $this->patchJson("/api/v1/article-providers/{$otherOffer['id']}", ['unit_cost' => 35000])->assertOk();
    expect(Article::find($article['id'])->unit_cost)->toEqual(40000);

    // Prix du principal : le coût suit
    $this->patchJson("/api/v1/article-providers/{$mainOffer->id}", ['unit_cost' => 42000])->assertOk();
    expect(Article::find($article['id'])->unit_cost)->toEqual(42000);

    // Coût de l'article modifié sur sa fiche : l'offre du principal suit
    $this->patchJson("/api/v1/articles/{$article['id']}", ['unit_cost' => 43000])->assertOk();
    expect($mainOffer->refresh()->unit_cost)->toEqual(43000);

    // L'autre devient principal : son prix devient le coût
    $this->postJson("/api/v1/article-providers/{$otherOffer['id']}/preferred")->assertOk()->assertJsonPath('data.is_preferred', true);
    $fresh = Article::find($article['id']);
    expect($fresh->provider_id)->toBe($other->id)->and($fresh->unit_cost)->toEqual(35000);

    // Fournisseur changé depuis la fiche de l'article, sans coût envoyé : il prend le prix de l'offre
    $this->patchJson("/api/v1/articles/{$article['id']}", ['provider_id' => $main->id])->assertOk()->assertJsonPath('data.unit_cost', 43000);
});

it('enlève un fournisseur, mais pas le principal tant qu\'il en reste d\'autres', function () {
    Sanctum::actingAs(userWithRole('manager'));
    [$main, $other] = Provider::factory()->count(2)->create();
    $article = articleWithProvider($main);
    $mainOffer = ArticleProvider::where(['article_id' => $article['id'], 'provider_id' => $main->id])->firstOrFail();
    $otherOffer = $this->postJson("/api/v1/articles/{$article['id']}/providers", ['provider_id' => $other->id])->json('data');

    $this->deleteJson("/api/v1/article-providers/{$mainOffer->id}")->assertStatus(422)
        ->assertJsonPath('message', "C'est le fournisseur principal : choisissez-en un autre avant de l'enlever.");
    $this->patchJson("/api/v1/article-providers/{$mainOffer->id}", ['is_active' => false])->assertStatus(422);
    $this->deleteJson("/api/v1/article-providers/{$otherOffer['id']}")->assertOk();
    $this->deleteJson("/api/v1/article-providers/{$mainOffer->id}")->assertOk();
    expect(Article::find($article['id'])->provider_id)->toBeNull();
});

it('pré-remplit une ligne d\'achat avec la référence et le prix du fournisseur de l\'achat', function () {
    Sanctum::actingAs(userWithRole('manager'));
    [$main, $other] = Provider::factory()->count(2)->create();
    $article = articleWithProvider($main);
    $this->postJson("/api/v1/articles/{$article['id']}/providers", ['provider_id' => $other->id, 'unit_cost' => 37000, 'provider_reference' => 'HIK-DOME-4'])->assertCreated();

    $atOther = $this->postJson('/api/v1/purchases', ['provider_id' => $other->id, 'lines' => [['article_id' => $article['id'], 'quantity' => 2]]])->json('data.lines.0');
    $atMain = $this->postJson('/api/v1/purchases', ['provider_id' => $main->id, 'lines' => [['article_id' => $article['id'], 'quantity' => 2]]])->json('data.lines.0');
    $atNew = $this->postJson('/api/v1/purchases', ['provider_id' => Provider::factory()->create()->id, 'lines' => [['article_id' => $article['id'], 'quantity' => 2]]])->json('data.lines.0');

    expect($atOther)->toMatchArray(['reference' => 'HIK-DOME-4', 'unit_cost' => 37000])
        ->and($atMain)->toMatchArray(['reference' => 'DS-2CD', 'unit_cost' => 40000])
        ->and($atNew)->toMatchArray(['reference' => 'DS-2CD', 'unit_cost' => 40000]);
});

it('enregistre le dernier prix payé ; le coût ne suit que le fournisseur principal', function () {
    Sanctum::actingAs(userWithRole('manager'));
    [$main, $other] = Provider::factory()->count(2)->create();
    $article = articleWithProvider($main);

    $receive = function (Provider $provider, float $cost, array $options = []) use ($article) {
        $purchase = $this->postJson('/api/v1/purchases', ['provider_id' => $provider->id, 'lines' => [['article_id' => $article['id'], 'quantity' => 1, 'unit_cost' => $cost]]])->json('data');
        $this->postJson("/api/v1/purchases/{$purchase['id']}/order")->assertOk();
        $this->postJson("/api/v1/purchases/{$purchase['id']}/receive", $options)->assertOk();
    };

    // Chez un autre fournisseur : son offre est créée avec le prix payé, le coût ne change pas
    $receive($other, 36000);
    $offer = ArticleProvider::where(['article_id' => $article['id'], 'provider_id' => $other->id])->firstOrFail();
    expect($offer)->unit_cost->toEqual(36000)->last_purchase_cost->toEqual(36000)
        ->and($offer->last_purchased_at->toDateString())->toBe(now()->toDateString())
        ->and(Article::find($article['id'])->unit_cost)->toEqual(40000);

    // Chez le principal : le coût prend le prix payé
    $receive($main, 41000);
    expect(Article::find($article['id'])->unit_cost)->toEqual(41000)
        ->and(ArticleProvider::where(['article_id' => $article['id'], 'provider_id' => $main->id])->value('unit_cost'))->toEqual(41000);

    // Sans mise à jour des coûts : seul le dernier prix payé change
    $receive($main, 50000, ['update_costs' => false]);
    $mainOffer = ArticleProvider::where(['article_id' => $article['id'], 'provider_id' => $main->id])->firstOrFail();
    expect(Article::find($article['id'])->unit_cost)->toEqual(41000)
        ->and($mainOffer)->unit_cost->toEqual(41000)->last_purchase_cost->toEqual(50000);
});

it('donne le fournisseur de l\'achat comme principal à un article qui n\'en a pas', function () {
    Sanctum::actingAs(userWithRole('accountant'));
    $article = Article::factory()->create(['unit_cost' => 30000]);
    $provider = Provider::factory()->create();
    $purchase = $this->postJson('/api/v1/purchases', ['provider_id' => $provider->id, 'lines' => [['article_id' => $article->id, 'quantity' => 1, 'unit_cost' => 32000]]])->json('data');
    $this->postJson("/api/v1/purchases/{$purchase['id']}/order")->assertOk();
    $this->postJson("/api/v1/purchases/{$purchase['id']}/receive")->assertOk();

    expect($article->refresh())->provider_id->toBe($provider->id)->unit_cost->toEqual(32000);
});

it('cache les prix des offres sans costs.view et réserve leur gestion à stock.update', function () {
    Sanctum::actingAs(userWithRole('manager'));
    $provider = Provider::factory()->create();
    $article = articleWithProvider($provider);

    // Le magasinier voit les prix d'achat et gère les offres
    Sanctum::actingAs(userWithRole('storekeeper'));
    expect($this->getJson("/api/v1/articles/{$article['id']}/providers")->assertOk()->json('data.0'))->toHaveKey('unit_cost');

    // Gestion du stock sans costs.view : ni lecture ni saisie des prix
    Sanctum::actingAs(userWithRole('project_manager')->givePermissionTo('stock.update'));
    $offer = $this->getJson("/api/v1/articles/{$article['id']}/providers")->assertOk()->json('data.0');
    expect($offer)->not->toHaveKeys(['unit_cost', 'last_purchase_cost'])->and($offer['provider_id'])->toBe($provider->id);
    $this->patchJson("/api/v1/article-providers/{$offer['id']}", ['provider_reference' => 'REF-FOURN'])->assertOk();
    $this->patchJson("/api/v1/article-providers/{$offer['id']}", ['unit_cost' => 1])->assertForbidden();

    Sanctum::actingAs(userWithRole('technician'));
    $techOffer = $this->getJson("/api/v1/articles/{$article['id']}/providers")->json('data.0');
    if ($techOffer !== null) {
        expect($techOffer)->not->toHaveKey('unit_cost');
    }
    $this->patchJson("/api/v1/article-providers/{$offer['id']}", ['provider_reference' => 'X'])->assertForbidden();
});

it('liste les articles que vend un fournisseur et copie les offres en dupliquant un article', function () {
    Sanctum::actingAs(userWithRole('manager'));
    [$main, $other] = Provider::factory()->count(2)->create();
    $article = articleWithProvider($main);
    $this->postJson("/api/v1/articles/{$article['id']}/providers", ['provider_id' => $other->id, 'unit_cost' => 39000])->assertCreated();

    $sold = $this->getJson("/api/v1/providers/{$other->id}/articles")->assertOk()->json('data');
    expect($sold)->toHaveCount(1)->and($sold[0])->toMatchArray(['article_id' => $article['id'], 'is_preferred' => false]);

    $copy = $this->postJson("/api/v1/articles/{$article['id']}/duplicate")->assertCreated()->json('data');
    expect(ArticleProvider::where('article_id', $copy['id'])->pluck('provider_id')->sort()->values()->all())->toBe(collect([$main->id, $other->id])->sort()->values()->all());
});
