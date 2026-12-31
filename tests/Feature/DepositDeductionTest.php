<?php

use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\Quote;
use App\Models\QuoteDeposit;
use Laravel\Sanctum\Sanctum;

/** Devis accepté d'un montant hors taxes donné, avec ses acomptes payés (sans facture d'acompte). */
function depositQuote(Client $client, int $net, array $paid = [], string $tax = 'none'): Quote
{
    $quote = Quote::factory()->create(['client_id' => $client->id, 'tax_mode' => $tax, 'vat_rate' => 18, 'issued_at' => '2026-10-01']);
    $quote->sections()->create(['title' => 'Fournitures'])->lines()->create(['designation' => 'Caméra', 'quantity' => 1, 'unit_cost' => $net, 'coefficient' => 1]);
    $quote->recalculate();
    $quote->forceFill(['status' => 'accepted'])->save();
    foreach ($paid as $amount) {
        $quote->deposits()->save(new QuoteDeposit(['label' => 'Avance', 'amount' => $amount, 'is_paid' => true, 'paid_at' => '2026-10-05']));
    }

    return $quote->refresh();
}

beforeEach(function () {
    Sanctum::actingAs(userWithRole('admin'));
    $this->client = Client::factory()->create(['name' => 'CBAO']);
    $this->invoice = fn (array $payload) => $this->postJson('/api/v1/invoices', $payload)->assertCreated()->json('data');
    $this->issue = fn (array $invoice) => $this->postJson("/api/v1/invoices/{$invoice['id']}/issue")->assertOk()->json('data');
    // Facture émise avant que l'acompte soit déduit (comme les factures déjà émises)
    $this->issuedBefore = function (Quote $quote, string $number, int $daysAgo) {
        $invoice = Invoice::find(($this->invoice)(['quote_id' => $quote->id])['id']);
        $invoice->forceFill(['number' => $number, 'status' => 'issued', 'issued_at' => now()->subDays($daysAgo)->toDateString()])->save();

        return $invoice;
    };
});

it("déduit les acomptes payés de chaque devis à l'émission d'une facture groupée", function () {
    $a = depositQuote($this->client, 1_000_000, [300_000], 'vat');
    $b = depositQuote($this->client, 500_000, [], 'vat');
    $c = depositQuote($this->client, 200_000, [50_000, 20_000], 'vat');
    $this->getJson("/api/v1/invoices/groupable-quotes?client_id={$this->client->id}")
        ->assertJsonPath('data.0.deposits_paid', 300_000)->assertJsonPath('data.1.deposits_paid', 0)->assertJsonPath('data.2.deposits_paid', 70_000);

    $draft = ($this->invoice)(['quote_ids' => [$a->id, $b->id, $c->id]]);
    expect($this->getJson("/api/v1/invoices/{$draft['id']}")->json('data.deductible_deposits'))->toBe(370_000)
        ->and(InvoicePayment::count())->toBe(0);

    $issued = ($this->issue)($draft);
    expect($issued)->toMatchArray(['total' => 2_006_000, 'paid_amount' => 370_000, 'deposits_amount' => 370_000, 'remaining_amount' => 1_636_000, 'deductible_deposits' => 0])
        ->and($issued['status']['value'])->toBe('partially_paid')
        ->and($issued['payments'][0])->toMatchArray(['amount' => 300_000, 'paid_at' => '2026-10-05', 'reference' => "Devis {$a->number}"])
        ->and($issued['payments'][0]['method']['label'])->toBe('Acompte');
    expect(substr($this->get("/api/v1/invoices/{$issued['id']}/pdf")->assertOk()->getContent(), 0, 4))->toBe('%PDF');
    $this->postJson("/api/v1/invoices/{$issued['id']}/deduct-deposits")->assertStatus(422);
});

it("déduit les acomptes des factures d'un relevé, une seule fois", function () {
    $a = ($this->issuedBefore)(depositQuote($this->client, 1_000_000, [400_000]), 'FAC-2026-0801', 30);
    $b = ($this->issuedBefore)(depositQuote($this->client, 500_000), 'FAC-2026-0802', 10);

    $statement = $this->postJson('/api/v1/invoice-statements', ['invoice_ids' => [$a->id, $b->id]])->assertCreated()->json('data');
    expect($statement)->toMatchArray(['total' => 1_500_000, 'paid_amount' => 400_000, 'deposits_amount' => 400_000, 'remaining_amount' => 1_100_000, 'deductible_deposits' => 0])
        ->and($statement['invoices'][0])->toMatchArray(['deposits_amount' => 400_000, 'remaining_amount' => 600_000]);
    expect($this->getJson("/api/v1/invoice-statements/{$statement['id']}/email-draft")->json('data.message'))->toContain('1 100 000 F CFA, acomptes de 400 000 F CFA déduits');
    expect(substr($this->get("/api/v1/invoice-statements/{$statement['id']}/pdf")->assertOk()->getContent(), 0, 4))->toBe('%PDF');

    $this->postJson('/api/v1/invoice-statements', ['invoice_ids' => [$a->id, $b->id]])->assertCreated()->assertJsonPath('data.remaining_amount', 1_100_000);
    expect(InvoicePayment::count())->toBe(1);
});

it("laisse le choix à la création, puis déduit d'un relevé existant", function () {
    $a = ($this->issuedBefore)(depositQuote($this->client, 1_000_000, [400_000]), 'FAC-2026-0803', 30);
    $b = ($this->issuedBefore)(depositQuote($this->client, 500_000), 'FAC-2026-0804', 10);
    $statement = $this->postJson('/api/v1/invoice-statements', ['invoice_ids' => [$a->id, $b->id], 'deduct_deposits' => false])->assertCreated()->json('data');
    expect($statement)->toMatchArray(['remaining_amount' => 1_500_000, 'deductible_deposits' => 400_000]);
    $url = "/api/v1/invoice-statements/{$statement['id']}/deduct-deposits";
    $this->postJson($url)->assertOk()->assertJsonPath('data.remaining_amount', 1_100_000)->assertJsonPath('data.deductible_deposits', 0);
    $this->postJson($url)->assertStatus(422);
});

it("déduit les acomptes d'une facture ajoutée à un relevé, sauf demande contraire", function (bool $deduct, int $remaining) {
    $a = ($this->issuedBefore)(depositQuote($this->client, 500_000), 'FAC-2026-0806', 30);
    $b = ($this->issuedBefore)(depositQuote($this->client, 300_000), 'FAC-2026-0807', 20);
    $added = ($this->issuedBefore)(depositQuote($this->client, 1_000_000, [400_000]), 'FAC-2026-0808', 10);
    $id = $this->postJson('/api/v1/invoice-statements', ['invoice_ids' => [$a->id, $b->id]])->assertCreated()->json('data.id');
    $this->patchJson("/api/v1/invoice-statements/{$id}", ['invoice_ids' => [$a->id, $b->id, $added->id], 'deduct_deposits' => $deduct])
        ->assertOk()->assertJsonPath('data.remaining_amount', $remaining);
})->with([[true, 1_400_000], [false, 1_800_000]]);

it("ne déduit pas deux fois : acompte facturé à part, ou déjà saisi à la main", function () {
    // Acompte avec sa facture : déjà compté dans « Déjà facturé »
    $quote = depositQuote($this->client, 1_000_000);
    $deposit = $quote->deposits()->save(new QuoteDeposit(['label' => 'Commande', 'amount' => 300_000]));
    $first = ($this->issue)(($this->invoice)(['quote_deposit_id' => $deposit->id]));
    $this->postJson("/api/v1/invoices/{$first['id']}/payments", ['amount' => 300_000, 'method' => 'cash'])->assertOk();
    expect($deposit->fresh()->is_paid)->toBeTrue();
    $rest = ($this->issue)(($this->invoice)(['quote_id' => $quote->id, 'scope' => 'remainder']));
    expect($rest)->toMatchArray(['total' => 700_000, 'paid_amount' => 0, 'remaining_amount' => 700_000]);

    // Acompte coché payé et saisi à la main comme paiement de la facture
    $manual = ($this->issuedBefore)($other = depositQuote($this->client, 600_000), 'FAC-2026-0805', 5);
    $this->postJson("/api/v1/invoices/{$manual->id}/payments", ['amount' => 200_000, 'method' => 'wave'])->assertOk();
    $other->deposits()->save(new QuoteDeposit(['label' => 'Avance', 'amount' => 200_000, 'is_paid' => true]));
    $this->getJson("/api/v1/invoices/{$manual->id}")->assertJsonPath('data.deductible_deposits', 0)->assertJsonPath('data.remaining_amount', 400_000);
});

it("sur un devis facturé en partie, ne déduit que ce qui serait demandé deux fois", function () {
    $quote = depositQuote($this->client, 1_000_000, [400_000]);
    // 60 % facturés + 40 % d'acompte = le devis : rien à déduire
    expect(($this->issue)(($this->invoice)(['quote_id' => $quote->id, 'percent' => 60]))['remaining_amount'])->toBe(600_000);
    // Le reliquat est couvert par l'acompte
    $rest = ($this->issue)(($this->invoice)(['quote_id' => $quote->id, 'scope' => 'remainder']));
    expect($rest)->toMatchArray(['total' => 400_000, 'remaining_amount' => 0])->and($rest['status']['value'])->toBe('paid');
});

it("protège un acompte déduit et le rend disponible quand on retire le paiement", function () {
    $quote = depositQuote($this->client, 1_000_000, [400_000]);
    $invoice = ($this->issue)(($this->invoice)(['quote_id' => $quote->id]));
    $deposit = $quote->deposits()->first();
    $this->patchJson("/api/v1/quote-deposits/{$deposit->id}", ['is_paid' => false])->assertStatus(422);
    $this->deleteJson("/api/v1/quote-deposits/{$deposit->id}")->assertStatus(422);
    $this->patchJson("/api/v1/quote-deposits/{$deposit->id}", ['label' => 'Avance de démarrage'])->assertOk();

    $this->deleteJson("/api/v1/invoice-payments/{$invoice['payments'][0]['id']}")->assertOk()
        ->assertJsonPath('data.remaining_amount', 1_000_000)->assertJsonPath('data.deductible_deposits', 400_000);
    $this->postJson("/api/v1/invoices/{$invoice['id']}/deduct-deposits")->assertOk()->assertJsonPath('data.remaining_amount', 600_000);
});
