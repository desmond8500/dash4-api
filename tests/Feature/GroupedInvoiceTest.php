<?php

use App\Models\Client;
use App\Models\Invoice;
use App\Models\Quote;
use App\Support\QuotePdf;
use Laravel\Sanctum\Sanctum;

/** Devis accepté du client, une ligne au prix donné (coefficient 1). */
function acceptedFor(Client $client, int $net, string $title, string $tax = 'vat'): array
{
    $quote = test()->postJson('/api/v1/quotes', ['client_id' => $client->id, 'title' => $title, 'tax_mode' => $tax])->assertCreated()->json('data');
    test()->postJson("/api/v1/quote-sections/{$quote['sections'][0]['id']}/lines", ['designation' => $title, 'category' => 'service', 'unit_cost' => $net, 'coefficient' => 1])->assertOk();
    test()->postJson("/api/v1/quotes/{$quote['id']}/status", ['status' => 'accepted'])->assertOk();

    return test()->getJson("/api/v1/quotes/{$quote['id']}")->json('data');
}

beforeEach(function () {
    Sanctum::actingAs(userWithRole('admin'));
    $this->client = Client::factory()->create(['name' => 'CBAO']);
});

it('crée une facture de plusieurs devis acceptés : une ligne par devis, taxe sur l\'ensemble', function () {
    $a = acceptedFor($this->client, 10_000, 'Batterie');
    $b = acceptedFor($this->client, 25_000, 'Moniteur');

    $invoice = $this->postJson('/api/v1/invoices', ['quote_ids' => [$b['id'], $a['id']], 'title' => 'Interventions de décembre'])->assertCreated()->json('data');
    expect($invoice)->toMatchArray(['title' => 'Interventions de décembre', 'quote_id' => null, 'subtotal' => 35_000, 'total' => 41_300])
        ->and(array_column($invoice['quotes'], 'id'))->toBe([$b['id'], $a['id']])
        ->and(array_column($invoice['lines'], 'source_quote_id'))->toBe([$b['id'], $a['id']])
        ->and($invoice['lines'][1]['designation'])->toBe("Devis {$a['number']} — Batterie");

    // Chaque devis est facturé pour sa part, plus rien à regrouper
    $quote = $this->getJson("/api/v1/quotes/{$a['id']}")->json('data');
    expect($quote)->toMatchArray(['invoiced_net' => 10_000, 'remaining_to_invoice' => 0])
        ->and($quote['invoices'][0])->toMatchArray(['id' => $invoice['id'], 'grouped' => true, 'subtotal' => 10_000]);
    $this->getJson("/api/v1/invoices/groupable-quotes?client_id={$this->client->id}")->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("/api/v1/invoices?quote_id={$a['id']}")->assertJsonPath('data.0.id', $invoice['id']);
    $this->postJson('/api/v1/invoices', ['quote_ids' => [$a['id'], $b['id']]])->assertStatus(422);
    $this->postJson('/api/v1/invoices', ['quote_id' => $a['id'], 'scope' => 'remainder'])->assertStatus(422);

    // Brouillon supprimé : les devis redeviennent à facturer
    $this->deleteJson("/api/v1/invoices/{$invoice['id']}")->assertOk();
    $this->getJson("/api/v1/invoices/groupable-quotes?client_id={$this->client->id}")->assertJsonCount(2, 'data');
    $this->getJson("/api/v1/quotes/{$a['id']}")->assertJsonPath('data.remaining_to_invoice', 10_000)->assertJsonCount(0, 'data.invoices');
});

it('ne reprend que le reste à facturer d\'un devis déjà facturé en partie, et rend sa part après un avoir', function () {
    $a = acceptedFor($this->client, 100_000, 'Alarme', 'none');
    $b = acceptedFor($this->client, 50_000, 'Caméra', 'none');
    $this->postJson('/api/v1/invoices', ['quote_id' => $a['id'], 'scope' => 'all', 'percent' => 40])->assertCreated();

    $this->getJson("/api/v1/invoices/groupable-quotes?client_id={$this->client->id}")
        ->assertJsonPath('data.0.invoiced_net', 40_000)->assertJsonPath('data.0.remaining_to_invoice', 60_000);
    $invoice = $this->postJson('/api/v1/invoices', ['quote_ids' => [$a['id'], $b['id']]])->assertCreated()->json('data');
    expect($invoice['subtotal'])->toBe(110_000)->and($invoice['title'])->toBe('Facture groupée')
        ->and($invoice['lines'][0]['reference'])->toContain('déjà facturés');

    // Avoir de la moitié : la moitié de la part de chaque devis redevient à facturer
    $this->postJson("/api/v1/invoices/{$invoice['id']}/issue")->assertOk();
    $this->postJson("/api/v1/invoices/{$invoice['id']}/credit-notes", ['reason' => 'Erreur', 'amount' => 55_000])->assertSuccessful();
    $this->getJson("/api/v1/quotes/{$b['id']}")->assertJsonPath('data.remaining_to_invoice', 25_000);
    $solde = $this->postJson('/api/v1/invoices', ['quote_id' => $b['id'], 'scope' => 'remainder'])->assertCreated()->json('data');
    expect($solde['subtotal'])->toBe(25_000);
});

it('refuse des devis de clients ou de taxes différents, non acceptés, groupés, ou un seul devis', function () {
    $a = acceptedFor($this->client, 10_000, 'Batterie');
    $post = fn (array $ids) => $this->postJson('/api/v1/invoices', ['quote_ids' => $ids]);

    $post([$a['id']])->assertStatus(422);
    $post([$a['id'], acceptedFor(Client::factory()->create(), 10_000, 'Autre')['id']])->assertStatus(422);
    $post([$a['id'], acceptedFor($this->client, 10_000, 'Sans taxe', 'none')['id']])->assertStatus(422);
    $draft = $this->postJson('/api/v1/quotes', ['client_id' => $this->client->id, 'title' => 'Brouillon', 'tax_mode' => 'vat'])->json('data');
    $post([$a['id'], $draft['id']])->assertStatus(422);
    $group = $this->postJson('/api/v1/quotes', ['client_id' => $this->client->id, 'title' => 'Groupe', 'kind' => 'grouped', 'tax_mode' => 'vat'])->json('data');
    $post([$a['id'], $group['id']])->assertStatus(422);
    expect(Invoice::count())->toBe(0);

    // Le commercial ne facture pas
    Sanctum::actingAs(userWithRole('sales'));
    $post([$a['id'], $a['id'] + 1])->assertForbidden();
    $this->getJson("/api/v1/invoices/groupable-quotes?client_id={$this->client->id}")->assertForbidden();
});

it('PDF : la liste des devis en première page, puis chaque devis ; un devis facturé ne se regroupe plus', function () {
    $a = acceptedFor($this->client, 10_000, 'Batterie');
    $b = acceptedFor($this->client, 25_000, 'Moniteur');
    $created = $this->postJson('/api/v1/invoices', ['quote_ids' => [$a['id'], $b['id']]])->json('data');

    expect(substr($this->get("/api/v1/invoices/{$created['id']}/pdf?proposal=1")->assertOk()->getContent(), 0, 4))->toBe('%PDF');
    $invoice = Invoice::find($created['id'])->load(['client.phones', 'client.emails', 'project', 'quote', 'bankAccount', 'lines', 'payments', 'creditNotes']);
    $html = view('pdf.invoice', ['company' => \App\Models\Company::current(), 'currency' => 'XOF', 'logo' => null, 'invoice' => $invoice,
        'signature' => null, 'stamp' => null, 'tracking' => null, ...QuotePdf::invoiceGrouped($invoice)])->render();
    $first = substr($html, 0, strpos($html, 'page-break-before'));
    expect($first)->toContain($a['number'])->toContain($b['number'])->toContain('2 devis regroupés')->not->toContain('Partie facturée')
        ->and(substr_count(substr($html, strlen($first)), '<div class="type">Facture</div>'))->toBe(2);

    // Exemple gardé par la CI, à vérifier à l'œil
    \Illuminate\Support\Facades\File::ensureDirectoryExists(storage_path('framework/testing/pdf-samples'));
    file_put_contents(storage_path('framework/testing/pdf-samples/facture-groupee.pdf'), $this->get("/api/v1/invoices/{$created['id']}/pdf")->getContent());

    $group = $this->postJson('/api/v1/quotes', ['client_id' => $this->client->id, 'title' => 'Groupe', 'kind' => 'grouped', 'tax_mode' => 'vat'])->json('data');
    $this->postJson("/api/v1/quotes/{$group['id']}/grouped-quotes", ['quote_ids' => [$a['id']]])->assertStatus(422);

    // Facture réglée : le suivi du devis le montre payé
    $this->postJson("/api/v1/invoices/{$invoice->id}/issue")->assertOk();
    $this->postJson("/api/v1/invoices/{$invoice->id}/payments", ['amount' => 41_300, 'method' => 'cash'])->assertOk();
    expect(QuotePdf::quoteTracking(Quote::find($a['id']))['rows'][0]['paid'])->toBeTrue();
});
