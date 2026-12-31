<?php

use App\Mail\QuoteMail;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\InvoiceStatement;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;

function statementInvoice(Client $client, int $total, string $number, int $daysAgo = 10, array $extra = []): Invoice
{
    $invoice = Invoice::query()->forceCreate([
        'number' => $number, 'client_id' => $client->id, 'title' => "Travaux {$number}", 'status' => 'issued',
        'issued_at' => now()->subDays($daysAgo)->toDateString(), 'due_at' => now()->addDays(20)->toDateString(),
        'tax_mode' => 'none', 'subtotal' => $total, 'total' => $total, ...$extra,
    ]);
    $invoice->lines()->forceCreate(['designation' => "Pose {$number}", 'quantity' => 1, 'unit_price' => $total, 'line_total' => $total]);

    return $invoice;
}

beforeEach(function () {
    Sanctum::actingAs(userWithRole('accountant'));
    $this->client = Client::factory()->create(['name' => 'CBAO']);
    $this->recent = statementInvoice($this->client, 50_000, 'FAC-2026-0102', 5);
    $this->old = statementInvoice($this->client, 100_000, 'FAC-2026-0101', 30);
});

it('groupe des factures émises dans un relevé, sans toucher aux factures', function () {
    $statement = $this->postJson('/api/v1/invoice-statements', ['invoice_ids' => [$this->recent->id, $this->old->id], 'title' => 'Décembre'])->assertCreated()->json('data');
    expect($statement)->toMatchArray(['number' => 'REL-'.now()->year.'-0001', 'title' => 'Décembre', 'invoices_count' => 2, 'total' => 150_000, 'remaining_amount' => 150_000])
        ->and(array_column($statement['invoices'], 'number'))->toBe(['FAC-2026-0101', 'FAC-2026-0102']);
    expect(Invoice::count())->toBe(2)->and($this->old->fresh()->number)->toBe('FAC-2026-0101');
    $this->getJson("/api/v1/invoices/{$this->old->id}")->assertJsonPath('data.statements.0.number', $statement['number']);
    $this->getJson("/api/v1/invoice-statements?client_id={$this->client->id}")->assertJsonCount(1, 'data')->assertJsonPath('data.0.remaining_amount', 150_000);
    $this->patchJson("/api/v1/invoice-statements/{$statement['id']}", ['title' => 'Travaux de décembre'])->assertJsonPath('data.title', 'Travaux de décembre');

    foreach (['', '?details=0'] as $query) {
        expect(substr($this->get("/api/v1/invoice-statements/{$statement['id']}/pdf{$query}")->assertOk()->getContent(), 0, 4))->toBe('%PDF');
    }

    // Exemple gardé par la CI, à vérifier à l'œil
    \Illuminate\Support\Facades\File::ensureDirectoryExists(storage_path('framework/testing/pdf-samples'));
    file_put_contents(storage_path('framework/testing/pdf-samples/releve-factures.pdf'), $this->get("/api/v1/invoice-statements/{$statement['id']}/pdf")->getContent());

    $this->deleteJson("/api/v1/invoice-statements/{$statement['id']}")->assertOk();
    expect(Invoice::count())->toBe(2)->and(InvoiceStatement::count())->toBe(0);
});

it('répartit un règlement global de la facture la plus ancienne à la plus récente', function () {
    $id = $this->postJson('/api/v1/invoice-statements', ['invoice_ids' => [$this->recent->id, $this->old->id]])->json('data.id');

    $this->postJson("/api/v1/invoice-statements/{$id}/payments", ['amount' => 150_001, 'method' => 'cheque'])->assertStatus(422);
    $this->postJson("/api/v1/invoice-statements/{$id}/payments", ['amount' => 120_000, 'method' => 'cheque', 'reference' => 'CHQ 12'])
        ->assertOk()->assertJsonPath('data.paid_amount', 120_000)->assertJsonPath('data.remaining_amount', 30_000);
    expect($this->old->fresh()->status->value)->toBe('paid')
        ->and($this->recent->fresh())->status->value->toBe('partially_paid')->paid_amount->toBe(20_000);
    expect(InvoicePayment::pluck('amount')->all())->toBe([100_000, 20_000])
        ->and(InvoicePayment::pluck('reference')->unique()->all())->toBe(['CHQ 12']);

    $this->postJson("/api/v1/invoice-statements/{$id}/payments", ['amount' => 30_000, 'method' => 'cash'])->assertOk()->assertJsonPath('data.remaining_amount', 0);
    $this->postJson("/api/v1/invoice-statements/{$id}/payments", ['amount' => 1, 'method' => 'cash'])->assertStatus(422);
});

it('refuse un brouillon, une facture soldée ou d\'un autre client, une seule facture, et les profils sans droit', function () {
    $post = fn (array $ids) => $this->postJson('/api/v1/invoice-statements', ['invoice_ids' => $ids]);
    $post([$this->old->id])->assertStatus(422);
    $post([$this->old->id, statementInvoice(Client::factory()->create(), 1000, 'FAC-2026-0103')->id])->assertStatus(422);
    $post([$this->old->id, statementInvoice($this->client, 1000, 'FAC-2026-0104', 1, ['status' => 'paid', 'paid_amount' => 1000])->id])->assertStatus(422);
    $post([$this->old->id, Invoice::factory()->create(['client_id' => $this->client->id])->id])->assertStatus(422);
    expect(InvoiceStatement::count())->toBe(0);

    Sanctum::actingAs(userWithRole('sales'));
    $post([$this->old->id, $this->recent->id])->assertForbidden();
    Sanctum::actingAs(userWithRole('technician'));
    $this->getJson('/api/v1/invoice-statements')->assertForbidden();
});

it('envoie le relevé par e-mail avec son PDF et le garde dans l\'historique ; le PDF détaille chaque facture', function () {
    Mail::fake();
    $statement = $this->postJson('/api/v1/invoice-statements', ['invoice_ids' => [$this->recent->id, $this->old->id]])->json('data');
    $draft = $this->getJson("/api/v1/invoice-statements/{$statement['id']}/email-draft")->assertOk()->json('data');
    expect($draft['message'])->toContain('FAC-2026-0101, FAC-2026-0102')->toContain('150 000');
    $this->postJson("/api/v1/invoice-statements/{$statement['id']}/send", ['to' => ['compta@cbao.sn'], 'subject' => 'Relevé', 'message' => 'Bonjour'])
        ->assertOk()->assertJsonPath('data.emails.0.attachments', [now()->format('Y-m-d')." - Relevé {$statement['number']} - CBAO.pdf"]);
    Mail::assertSent(QuoteMail::class, fn (QuoteMail $m) => $m->hasTo('compta@cbao.sn'));

    // Une facture annulée reste listée, sans compter
    $this->recent->forceFill(['status' => 'cancelled'])->save();
    $this->getJson("/api/v1/invoice-statements/{$statement['id']}")->assertJsonPath('data.remaining_amount', 100_000)->assertJsonPath('data.invoices_count', 2);
});

it('modifie un relevé : date, texte, factures ajoutées et retirées, sans toucher aux paiements', function () {
    $statement = $this->postJson('/api/v1/invoice-statements', ['invoice_ids' => [$this->recent->id, $this->old->id]])->json('data');
    $url = "/api/v1/invoice-statements/{$statement['id']}";
    $third = statementInvoice($this->client, 30_000, 'FAC-2026-0105', 2);

    // La facture la plus ancienne est soldée : elle peut rester dans le relevé
    $this->postJson("{$url}/payments", ['amount' => 100_000, 'method' => 'cash'])->assertOk();
    $this->patchJson($url, ['title' => 'Relevé corrigé', 'issued_at' => '2026-12-15', 'notes' => 'À régler avant fin janvier', 'invoice_ids' => [$this->old->id, $this->recent->id, $third->id]])
        ->assertOk()->assertJsonPath('data.number', $statement['number'])->assertJsonPath('data.title', 'Relevé corrigé')->assertJsonPath('data.issued_at', '2026-12-15')
        ->assertJsonPath('data.notes', 'À régler avant fin janvier')->assertJsonPath('data.invoices_count', 3)->assertJsonPath('data.remaining_amount', 80_000);

    $this->patchJson($url, ['invoice_ids' => [$this->recent->id, $third->id]])->assertOk()->assertJsonPath('data.total', 80_000)->assertJsonPath('data.title', 'Relevé corrigé');
    expect($this->old->fresh())->status->value->toBe('paid')->paid_amount->toBe(100_000);

    // Retirée puis soldée : elle ne revient pas
    $this->patchJson($url, ['invoice_ids' => [$this->recent->id, $this->old->id]])->assertStatus(422);
});

it('refuse de laisser moins de deux factures, ou d\'ajouter un brouillon ou la facture d\'un autre client', function () {
    $id = $this->postJson('/api/v1/invoice-statements', ['invoice_ids' => [$this->recent->id, $this->old->id]])->json('data.id');
    $patch = fn (array $ids) => $this->patchJson("/api/v1/invoice-statements/{$id}", ['title' => 'Non enregistré', 'invoice_ids' => $ids]);
    $kept = [$this->recent->id, $this->old->id];
    $patch([$this->old->id])->assertStatus(422);
    $patch([...$kept, statementInvoice(Client::factory()->create(), 1000, 'FAC-2026-0106')->id])->assertStatus(422);
    $patch([...$kept, Invoice::factory()->create(['client_id' => $this->client->id])->id])->assertStatus(422);
    $patch([...$kept, 999_999])->assertNotFound();
    expect(InvoiceStatement::find($id))->title->toBe('Relevé de factures')->and(InvoiceStatement::find($id)->invoices()->count())->toBe(2);

    Sanctum::actingAs(userWithRole('technician'));
    $patch($kept)->assertForbidden();
});

it('ordonne les factures à la main, sans changer la répartition des règlements, puis revient à l\'ordre des dates', function () {
    $statement = $this->postJson('/api/v1/invoice-statements', ['invoice_ids' => [$this->recent->id, $this->old->id]])->assertJsonPath('data.manual_order', false)->json('data');
    $url = "/api/v1/invoice-statements/{$statement['id']}";
    $third = statementInvoice($this->client, 30_000, 'FAC-2026-0107', 60);
    $numbers = fn ($response) => array_column($response->assertOk()->json('data.invoices'), 'number');

    expect($numbers($this->patchJson($url, ['invoice_ids' => [$this->recent->id, $this->old->id], 'manual_order' => true])->assertJsonPath('data.manual_order', true)))
        ->toBe(['FAC-2026-0102', 'FAC-2026-0101']);
    // Ajoutée : à la fin, même plus ancienne et quel que soit l'ordre envoyé ; un autre changement garde l'ordre
    expect($numbers($this->patchJson($url, ['invoice_ids' => [$third->id, $this->old->id, $this->recent->id]])))->toBe(['FAC-2026-0102', 'FAC-2026-0101', 'FAC-2026-0107']);
    expect($numbers($this->patchJson($url, ['title' => 'Trié'])))->toBe(['FAC-2026-0102', 'FAC-2026-0101', 'FAC-2026-0107']);
    expect($this->getJson("{$url}/email-draft")->json('data.message'))->toContain('FAC-2026-0102, FAC-2026-0101, FAC-2026-0107');
    expect(substr($this->get("{$url}/pdf")->assertOk()->getContent(), 0, 4))->toBe('%PDF');

    // Le règlement va toujours à la plus ancienne d'abord
    $this->postJson("{$url}/payments", ['amount' => 30_000, 'method' => 'cash'])->assertOk();
    expect($third->fresh()->status->value)->toBe('paid')->and($this->recent->fresh()->paid_amount)->toBe(0);

    expect($numbers($this->patchJson($url, ['invoice_ids' => [$this->recent->id, $this->old->id, $third->id], 'manual_order' => false])->assertJsonPath('data.manual_order', false)))
        ->toBe(['FAC-2026-0107', 'FAC-2026-0101', 'FAC-2026-0102']);
});
