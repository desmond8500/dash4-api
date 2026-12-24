<?php

use App\Models\Client;
use App\Models\Quote;
use App\Support\QuotePdf;
use Laravel\Sanctum\Sanctum;

/** Petit devis sans taxe du client, une ligne : coût × coefficient. */
function smallQuote(Client $client, int $cost, string $title = 'Dépannage'): array
{
    $quote = test()->postJson('/api/v1/quotes', ['client_id' => $client->id, 'title' => $title, 'tax_mode' => 'none'])->assertCreated()->json('data');
    test()->postJson("/api/v1/quote-sections/{$quote['sections'][0]['id']}/lines", ['designation' => $title, 'category' => 'service', 'unit_cost' => $cost])->assertOk();

    return test()->getJson("/api/v1/quotes/{$quote['id']}")->json('data');
}

function groupedQuote(Client $client): array
{
    return test()->postJson('/api/v1/quotes', ['client_id' => $client->id, 'title' => 'Interventions de novembre', 'kind' => 'grouped', 'tax_mode' => 'vat'])
        ->assertCreated()->assertJsonPath('data.kind.value', 'grouped')->json('data');
}

beforeEach(function () {
    Sanctum::actingAs(userWithRole('admin'));
    $this->client = Client::factory()->create(['name' => 'CBAO']);
});

it('regroupe les petits devis d\'un client : une ligne par devis au net HT, TVA sur l\'ensemble', function () {
    $a = smallQuote($this->client, 10_000, 'Remplacement batterie');
    $b = smallQuote($this->client, 25_000, 'Remplacement moniteur');
    $group = groupedQuote($this->client);
    expect($group['sections'][0]['title'])->toBe('Devis regroupés');

    $group = $this->postJson("/api/v1/quotes/{$group['id']}/grouped-quotes", ['quote_ids' => [$a['id'], $b['id']]])->assertOk()->json('data');

    expect($group['grouped_quotes'])->toHaveCount(2)
        ->and(collect($group['grouped_quotes'])->pluck('number')->all())->toBe([$a['number'], $b['number']]);
    $lines = $group['sections'][0]['lines'];
    expect($lines)->toHaveCount(2)
        ->and($lines[0]['designation'])->toBe("Devis {$a['number']} — Remplacement batterie")
        ->and($lines[0]['source_quote_id'])->toBe($a['id']);
    expect($group['subtotal'])->toBe(35_000)->and($group['total'])->toBe(41_300);
    expect(Quote::find($a['id'])->group_quote_id)->toBe($group['id']);
    $this->getJson("/api/v1/quotes/{$a['id']}")->assertJsonPath('data.group_quote.number', $group['number']);
});

it('tient à jour la ligne quand un devis regroupé change, et la retire quand on le retire', function () {
    $a = smallQuote($this->client, 10_000);
    $b = smallQuote($this->client, 20_000);
    $group = groupedQuote($this->client);
    $this->postJson("/api/v1/quotes/{$group['id']}/grouped-quotes", ['quote_ids' => [$a['id'], $b['id']]])->assertOk();

    // Une ligne de plus dans le devis A : le devis groupé suit
    $this->postJson("/api/v1/quote-sections/{$a['sections'][0]['id']}/lines", ['designation' => 'Déplacement', 'category' => 'service', 'unit_cost' => 5_000])->assertOk();
    expect(Quote::find($group['id'])->subtotal)->toBe(35_000);

    $group = $this->deleteJson("/api/v1/quotes/{$group['id']}/grouped-quotes/{$b['id']}")->assertOk()->json('data');
    expect($group['grouped_quotes'])->toHaveCount(1)->and($group['subtotal'])->toBe(15_000);
    expect(Quote::find($b['id'])->group_quote_id)->toBeNull();

    // Devis regroupé supprimé : il quitte le devis groupé
    $this->deleteJson("/api/v1/quotes/{$a['id']}")->assertOk();
    expect(Quote::find($group['id'])->subtotal)->toBe(0);
});

it('refuse les devis d\'un autre client, déjà regroupés, refusés, facturés ou groupés', function () {
    $group = groupedQuote($this->client);
    $other = smallQuote(Client::factory()->create(), 10_000);
    $this->postJson("/api/v1/quotes/{$group['id']}/grouped-quotes", ['quote_ids' => [$other['id']]])
        ->assertStatus(422)->assertJsonPath('message', "Le devis {$other['number']} n'est pas du même client que le devis groupé.");

    $taken = smallQuote($this->client, 10_000);
    $first = groupedQuote($this->client);
    $this->postJson("/api/v1/quotes/{$first['id']}/grouped-quotes", ['quote_ids' => [$taken['id']]])->assertOk();
    $this->postJson("/api/v1/quotes/{$group['id']}/grouped-quotes", ['quote_ids' => [$taken['id']]])->assertStatus(422);

    $refused = smallQuote($this->client, 10_000);
    $this->postJson("/api/v1/quotes/{$refused['id']}/status", ['status' => 'sent'])->assertOk();
    $this->postJson("/api/v1/quotes/{$refused['id']}/status", ['status' => 'refused'])->assertOk();
    $this->postJson("/api/v1/quotes/{$group['id']}/grouped-quotes", ['quote_ids' => [$refused['id']]])->assertStatus(422);

    $invoiced = smallQuote($this->client, 10_000);
    $this->postJson("/api/v1/quotes/{$invoiced['id']}/status", ['status' => 'accepted'])->assertOk();
    $this->postJson('/api/v1/invoices', ['quote_id' => $invoiced['id']])->assertCreated();
    $this->postJson("/api/v1/quotes/{$group['id']}/grouped-quotes", ['quote_ids' => [$invoiced['id']]])
        ->assertStatus(422)->assertJsonPath('message', "Le devis {$invoiced['number']} est déjà facturé : il ne peut pas être regroupé.");

    $this->postJson("/api/v1/quotes/{$group['id']}/grouped-quotes", ['quote_ids' => [$first['id']]])->assertStatus(422);
    $this->postJson("/api/v1/quotes/{$taken['id']}/grouped-quotes", ['quote_ids' => [$refused['id']]])
        ->assertStatus(422)->assertJsonPath('message', "Ce devis n'est pas un devis groupé.");
});

it('propose seulement les devis du client que l\'on peut encore regrouper', function () {
    $free = smallQuote($this->client, 10_000);
    $taken = smallQuote($this->client, 10_000);
    smallQuote(Client::factory()->create(), 10_000);
    $group = groupedQuote($this->client);
    $this->postJson("/api/v1/quotes/{$group['id']}/grouped-quotes", ['quote_ids' => [$taken['id']]])->assertOk();

    $ids = collect($this->getJson("/api/v1/quotes?groupable_for={$group['id']}")->assertOk()->json('data'))->pluck('id')->all();
    expect($ids)->toBe([$free['id']]);
    expect(collect($this->getJson("/api/v1/quotes?client_id={$this->client->id}&kind=grouped")->json('data'))->pluck('id')->all())->toBe([$group['id']]);
});

it('facture le devis groupé en une fois, jamais un devis regroupé seul', function () {
    $a = smallQuote($this->client, 10_000);
    $b = smallQuote($this->client, 20_000);
    $group = groupedQuote($this->client);
    $group = $this->postJson("/api/v1/quotes/{$group['id']}/grouped-quotes", ['quote_ids' => [$a['id'], $b['id']]])->json('data');

    // Les lignes reprises ne se modifient pas dans le devis groupé
    $line = $group['sections'][0]['lines'][0]['id'];
    $this->patchJson("/api/v1/quote-lines/{$line}", ['quantity' => 3])->assertStatus(422);
    $this->deleteJson("/api/v1/quote-lines/{$line}")->assertStatus(422);

    $this->postJson("/api/v1/quotes/{$a['id']}/status", ['status' => 'accepted'])->assertOk();
    $this->postJson('/api/v1/invoices', ['quote_id' => $a['id']])
        ->assertStatus(422)->assertJsonPath('message', "Ce devis est regroupé dans le devis {$group['number']} : facturez le devis groupé.");

    $this->postJson("/api/v1/quotes/{$group['id']}/status", ['status' => 'accepted'])->assertOk();
    $invoice = $this->postJson('/api/v1/invoices', ['quote_id' => $group['id']])->assertCreated()->json('data');
    expect($invoice['total'])->toBe(35_400);
});

it('PDF du devis groupé : la liste des devis en première page, puis chaque devis sur ses pages, puis le suivi', function () {
    $a = smallQuote($this->client, 10_000, 'Remplacement batterie');
    $b = smallQuote($this->client, 20_000, 'Remplacement moniteur');
    $group = groupedQuote($this->client);
    $this->postJson("/api/v1/quotes/{$group['id']}/grouped-quotes", ['quote_ids' => [$a['id'], $b['id']]])->assertOk();

    expect(substr($this->get("/api/v1/quotes/{$group['id']}/pdf")->assertOk()->getContent(), 0, 4))->toBe('%PDF');

    $quote = Quote::find($group['id'])->load(['client.phones', 'client.emails', 'project', 'bankAccount', 'sections.lines', 'deposits', 'documents',
        'groupedQuotes.project', 'groupedQuotes.client.phones', 'groupedQuotes.client.emails', 'groupedQuotes.sections.lines']);
    $html = view('pdf.quote', ['company' => \App\Models\Company::current(), 'currency' => 'XOF', 'logo' => null, 'quote' => $quote,
        'neutral' => false, 'signature' => null, 'stamp' => null, 'tracking' => QuotePdf::quoteTracking($quote)])->render();

    // Première page : la liste des devis, sans leurs lignes
    $first = substr($html, 0, strpos($html, 'page-break-before'));
    expect($first)->toContain('Devis groupé')->toContain($a['number'])->toContain($b['number'])
        ->not->toContain('Sous-total');
    // Puis un devis par page, comme un devis ordinaire, dans l'ordre ; le suivi à la fin
    $posA = strpos($html, "#{$a['number']}");
    $posB = strpos($html, "#{$b['number']}");
    $posTracking = strpos($html, 'Déposé');
    expect($posA)->toBeGreaterThan(strlen($first))->and($posB)->toBeGreaterThan($posA)->and($posTracking)->toBeGreaterThan($posB);
    expect(substr_count($html, 'page-break-before: always'))->toBeGreaterThanOrEqual(3);
});

it('PDF de la facture du devis groupé : la liste des devis en première page, puis chaque devis, puis le suivi', function () {
    $a = smallQuote($this->client, 10_000, 'Remplacement batterie');
    $b = smallQuote($this->client, 20_000, 'Remplacement moniteur');
    $group = groupedQuote($this->client);
    $this->postJson("/api/v1/quotes/{$group['id']}/grouped-quotes", ['quote_ids' => [$a['id'], $b['id']]])->assertOk();
    $this->postJson("/api/v1/quotes/{$group['id']}/status", ['status' => 'accepted'])->assertOk();
    $created = $this->postJson('/api/v1/invoices', ['quote_id' => $group['id']])->assertCreated()->json('data');

    expect(substr($this->get("/api/v1/invoices/{$created['id']}/pdf")->assertOk()->getContent(), 0, 4))->toBe('%PDF');

    $invoice = \App\Models\Invoice::find($created['id'])->load(['client.phones', 'client.emails', 'project', 'quote', 'bankAccount', 'lines', 'payments', 'creditNotes']);
    $grouped = QuotePdf::invoiceGrouped($invoice);
    expect(collect($grouped['groupedRows'])->map(fn ($r) => $r['quote']->number)->all())->toBe([$a['number'], $b['number']])
        ->and($grouped['otherLines'])->toHaveCount(0);

    $html = view('pdf.invoice', ['company' => \App\Models\Company::current(), 'currency' => 'XOF', 'logo' => null, 'invoice' => $invoice,
        'signature' => null, 'stamp' => null, 'tracking' => QuotePdf::invoiceTracking($invoice), ...$grouped])->render();

    expect($html)->not->toContain('Bon pour accord');

    // Première page : la facture avec la liste des devis, sans leurs lignes
    $first = substr($html, 0, strpos($html, 'page-break-before'));
    expect($first)->toContain('Facture')->toContain($a['number'])->toContain($b['number'])->toContain('Remplacement moniteur')
        ->not->toContain('Sous-total');
    // Puis chaque devis sur ses pages, sous le titre « Facture » et le numéro de la facture, dans l'ordre ; le suivi à la fin
    $rest = substr($html, strlen($first));
    $posA = strpos($rest, "Devis :</span> {$a['number']}");
    $posB = strpos($rest, "Devis :</span> {$b['number']}");
    $posTracking = strpos($rest, 'Déposé');
    expect($posA)->not->toBeFalse()->and($posB)->toBeGreaterThan($posA)->and($posTracking)->toBeGreaterThan($posB);
    expect(substr_count($rest, '<div class="type">Facture</div>'))->toBe(2)
        ->and($rest)->not->toContain('<div class="type">Devis</div>')
        ->and($rest)->not->toContain("#{$a['number']}")
        ->and(substr_count($rest, '#brouillon'))->toBe(2);

    // Facture d'un devis ordinaire : rien de plus
    $plain = \App\Models\Invoice::factory()->create();
    expect(QuotePdf::invoiceGrouped($plain->load('quote', 'lines'))['groupedQuotes'])->toHaveCount(0);
});
