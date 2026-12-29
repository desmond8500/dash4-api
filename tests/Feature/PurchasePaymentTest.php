<?php

use App\Models\Article;
use App\Models\Provider;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

function orderedPurchase(array $line = ['designation' => 'Câble', 'quantity' => 10, 'unit_cost' => 5000], string $tax = 'vat'): array
{
    $purchase = test()->postJson('/api/v1/purchases', ['provider_id' => Provider::factory()->create()->id, 'tax_mode' => $tax, 'lines' => [$line]])->json('data');

    return test()->postJson("/api/v1/purchases/{$purchase['id']}/order")->json('data');
}

it('enregistre plusieurs paiements fournisseur jusqu\'au solde', function () {
    Sanctum::actingAs(userWithRole('accountant'));
    $purchase = orderedPurchase();
    expect($purchase['total'])->toBe(59000)
        ->and($purchase['payment_status']['label'])->toBe('Non payé')
        ->and($purchase['can']['pay'])->toBeTrue();

    $partial = $this->postJson("/api/v1/purchases/{$purchase['id']}/payments", ['amount' => 20000, 'method' => 'wave', 'reference' => 'TX-1'])
        ->assertOk()->json('data');
    expect($partial)->toMatchArray(['paid_amount' => 20000, 'remaining_amount' => 39000])
        ->and($partial['payment_status']['label'])->toBe('Payé en partie')
        ->and($partial['payments'][0]['method']['label'])->toBe('Wave');

    $this->postJson("/api/v1/purchases/{$purchase['id']}/payments", ['amount' => 40000, 'method' => 'cash'])
        ->assertJsonValidationErrors('amount');
    $paid = $this->postJson("/api/v1/purchases/{$purchase['id']}/payments", ['amount' => 39000, 'method' => 'cash'])->json('data');
    expect($paid['payment_status']['value'])->toBe('paid')->and($paid['remaining_amount'])->toBe(0);
    $this->postJson("/api/v1/purchases/{$purchase['id']}/payments", ['amount' => 1, 'method' => 'cash'])
        ->assertStatus(422)->assertJsonPath('message', 'Cet achat est déjà entièrement payé.');

    // Suppression : le statut revient en arrière ; un achat payé ne s'annule pas
    $this->postJson("/api/v1/purchases/{$purchase['id']}/cancel")->assertStatus(422);
    $back = $this->deleteJson('/api/v1/purchase-payments/'.$paid['payments'][1]['id'])->json('data');
    expect($back['payment_status']['value'])->toBe('partial')->and($back['paid_amount'])->toBe(20000);
});

it('refuse un paiement avant la commande, et aux profils sans les prix d\'achat', function () {
    Sanctum::actingAs(userWithRole('accountant'));
    $draft = $this->postJson('/api/v1/purchases', ['provider_id' => Provider::factory()->create()->id,
        'lines' => [['designation' => 'Câble', 'quantity' => 1, 'unit_cost' => 1000]]])->json('data');
    $this->postJson("/api/v1/purchases/{$draft['id']}/payments", ['amount' => 500, 'method' => 'cash'])
        ->assertStatus(422)->assertJsonPath('message', "Commandez cet achat avant d'enregistrer un paiement.");
    $ordered = orderedPurchase();

    Sanctum::actingAs(userWithRole('storekeeper'));
    $this->postJson("/api/v1/purchases/{$ordered['id']}/payments", ['amount' => 500, 'method' => 'cash'])->assertForbidden();
    expect($this->getJson("/api/v1/purchases/{$ordered['id']}")->json('data.can.pay'))->toBeFalse();
});

it('n\'enregistre qu\'une fois un paiement envoyé deux fois (client_uuid)', function () {
    Sanctum::actingAs(userWithRole('accountant'));
    $purchase = orderedPurchase(tax: 'none');
    $uuid = (string) Str::uuid();
    $this->postJson("/api/v1/purchases/{$purchase['id']}/payments", ['client_uuid' => $uuid, 'amount' => 1000, 'method' => 'cash'])->assertOk();
    $again = $this->postJson("/api/v1/purchases/{$purchase['id']}/payments", ['client_uuid' => $uuid, 'amount' => 1000, 'method' => 'cash'])->json('data');
    expect($again['payments'])->toHaveCount(1)->and($again['paid_amount'])->toBe(1000);
});

it('compte les paiements fournisseur dans le bilan et le FEC, pas les réceptions', function () {
    Sanctum::actingAs(userWithRole('accountant'));
    $purchase = orderedPurchase();
    $this->postJson("/api/v1/purchases/{$purchase['id']}/receive")->assertOk();
    expect($this->getJson('/api/v1/accounting/summary')->json('data.out'))->toBe(0);

    $this->postJson("/api/v1/purchases/{$purchase['id']}/payments", ['amount' => 59000, 'method' => 'bank_transfer']);
    expect($this->getJson('/api/v1/accounting/summary')->json('data.out'))->toBe(59000);

    // Période d'au moins deux jours : SQLite garde la date avec l'heure (00:00:00)
    [$today, $tomorrow] = [now()->toDateString(), now()->addDay()->toDateString()];
    $fec = $this->get("/api/v1/exports/fec?from={$today}&to={$tomorrow}")->assertOk()->streamedContent();
    $lines = array_map(fn ($l) => explode("\t", $l), array_filter(explode("\r\n", $fec)));
    $bank = array_values(array_filter($lines, fn ($l) => $l[0] === 'BQ'));
    expect($bank)->toHaveCount(2)
        ->and($bank[0][10])->toBe("Paiement fournisseur {$purchase['number']}");
    $csv = $this->get("/api/v1/exports/purchase_payments?from={$today}&to={$tomorrow}")->assertOk()->streamedContent();
    expect($csv)->toContain($purchase['number'])->toContain('Virement');
});

it('passe par une demande de prix : numéro DP, PDF sans prix, prix saisis puis commande', function () {
    Mail::fake();
    Sanctum::actingAs(userWithRole('accountant'));
    $provider = Provider::factory()->create(['email' => 'ventes@fournisseur.sn']);
    $article = Article::factory()->create(['unit_cost' => 0]);
    $purchase = $this->postJson('/api/v1/purchases', ['provider_id' => $provider->id, 'lines' => [['article_id' => $article->id, 'quantity' => 5]]])->json('data');
    expect($purchase['can']['price_request'])->toBeTrue();

    $request = $this->postJson("/api/v1/purchases/{$purchase['id']}/price-request")->assertOk()->json('data');
    expect($request['status']['label'])->toBe('Demande de prix')
        ->and($request['price_request_number'])->toBe('DP-'.now()->year.'-0001')
        ->and($request['can']['edit'])->toBeTrue()
        ->and($request['can']['price_request'])->toBeFalse();
    $this->postJson("/api/v1/purchases/{$purchase['id']}/price-request")->assertStatus(422);
    $this->postJson("/api/v1/purchases/{$purchase['id']}/receive")->assertStatus(422);

    expect(substr($this->get("/api/v1/purchases/{$purchase['id']}/pdf?document=price_request")->assertOk()->getContent(), 0, 4))->toBe('%PDF');
    $this->getJson("/api/v1/purchases/{$purchase['id']}/email-draft")
        ->assertJsonPath('data.suggestions.0.email', 'ventes@fournisseur.sn')
        ->assertJsonPath('data.subject', "Demande de prix {$request['price_request_number']}");
    $sent = $this->postJson("/api/v1/purchases/{$purchase['id']}/send", ['to' => ['ventes@fournisseur.sn'], 'subject' => 'Demande de prix', 'message' => 'Bonjour'])
        ->assertOk()->json('data');
    expect($sent['emails'])->toHaveCount(1)->and($sent['emails'][0]['attachments'][0])->toContain('Demande de prix');
    // Bon de commande : seulement une fois commandé
    $this->postJson("/api/v1/purchases/{$purchase['id']}/send", ['document' => 'purchase_order', 'to' => ['a@b.sn'], 'subject' => 'BC', 'message' => 'x'])
        ->assertStatus(422);

    // Prix reçus, puis commande
    $this->patchJson("/api/v1/purchase-lines/{$purchase['lines'][0]['id']}", ['unit_cost' => 12000])->assertOk()
        ->assertJsonPath('data.subtotal', 60000);
    $ordered = $this->postJson("/api/v1/purchases/{$purchase['id']}/order")->assertOk()->json('data');
    expect($ordered['status']['value'])->toBe('ordered')->and($ordered['price_request_number'])->toBe($request['price_request_number']);
    $this->postJson("/api/v1/purchases/{$purchase['id']}/send", ['document' => 'purchase_order', 'to' => ['ventes@fournisseur.sn'], 'subject' => 'BC', 'message' => 'Bonjour'])
        ->assertOk()->assertJsonCount(2, 'data.emails');

    // Document de la fiche et fichier ajouté, gardé dans la fiche
    \Illuminate\Support\Facades\Storage::fake('local');
    $file = fn (string $name) => \Illuminate\Http\UploadedFile::fake()->create($name, 10);
    $json = ['Accept' => 'application/json'];
    $doc = $this->post("/api/v1/purchases/{$purchase['id']}/documents", ['file' => $file('annexe.pdf')], $json)->assertCreated()->json('data.id');
    $this->post("/api/v1/purchases/{$purchase['id']}/send", ['document' => 'purchase_order', 'to' => ['a@b.sn'], 'subject' => 'X', 'message' => 'Y', 'document_ids' => [$doc], 'files' => [$file('photo.zip')], 'keep_files' => '1'], $json)->assertOk();
    \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\QuoteMail::class, fn ($m) => array_slice(array_column($m->files, 'name'), 1) === ['annexe.pdf', 'photo.zip']);
    $this->getJson("/api/v1/purchases/{$purchase['id']}/documents")->assertJsonCount(2, 'data');
});

it('ne réceptionne qu\'une fois une réception envoyée deux fois depuis le mobile', function () {
    Sanctum::actingAs(userWithRole('accountant'));
    $article = Article::factory()->inStock(0)->create();
    $purchase = orderedPurchase(['article_id' => $article->id, 'quantity' => 6, 'unit_cost' => 1000]);

    Sanctum::actingAs(userWithRole('storekeeper'));
    $uuid = (string) Str::uuid();
    $payload = ['client_uuid' => $uuid, 'lines' => [['id' => $purchase['lines'][0]['id'], 'quantity' => 2]]];
    $this->postJson("/api/v1/purchases/{$purchase['id']}/receive", $payload)->assertOk();
    $again = $this->postJson("/api/v1/purchases/{$purchase['id']}/receive", $payload)->assertOk()->json('data');

    expect($again['receptions'])->toHaveCount(1)
        ->and($again['lines'][0]['received_quantity'])->toEqual(2)
        ->and($article->refresh()->quantity)->toEqual(2);
});

it('laisse le magasinier joindre la photo de la facture fournisseur', function () {
    \Illuminate\Support\Facades\Storage::fake(\App\Models\Document::DISK);
    Sanctum::actingAs(userWithRole('accountant'));
    $purchase = orderedPurchase();

    Sanctum::actingAs(userWithRole('storekeeper'));
    $this->post("/api/v1/purchases/{$purchase['id']}/documents", [
        'file' => \Illuminate\Http\UploadedFile::fake()->image('facture.jpg'),
        'name' => 'Facture fournisseur',
    ])->assertCreated()->assertJsonPath('data.name', 'Facture fournisseur');
});
