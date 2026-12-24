<?php

use App\Models\Invoice;
use App\Models\Quote;
use App\Support\QuotePdf;
use Illuminate\Support\Carbon;

/** Page de suivi « Déposé / Payé » en noir et blanc à la fin des devis, acomptes et factures. */
it('suit un devis : déposé à l\'envoi, chaque acompte payé ou non, puis le solde', function () {
    $quote = Quote::factory()->create();
    $quote->forceFill(['total' => 1_000_000, 'sent_at' => Carbon::parse('2026-11-20 10:00')])->saveQuietly();
    $quote->deposits()->create(['label' => '40 % à la commande', 'amount' => 400_000, 'is_paid' => true, 'paid_at' => '2026-11-22']);
    $quote->deposits()->create(['label' => '30 % à la livraison', 'amount' => 300_000]);

    $tracking = QuotePdf::quoteTracking($quote->refresh());
    $rows = $tracking['rows'];

    expect($rows)->toHaveCount(4);
    expect($rows[0]['label'])->toBe('Devis '.$quote->number)
        ->and($rows[0]['deposited_at']->toDateString())->toBe('2026-11-20')
        ->and($rows[0]['payable'])->toBeFalse();
    expect($rows[1]['paid'])->toBeTrue()->and($rows[1]['paid_at']->toDateString())->toBe('2026-11-22');
    expect($rows[2]['paid'])->toBeFalse()->and($rows[2]['deposited_at'])->toBeNull();
    expect($rows[3]['label'])->toBe('Solde')->and((int) $rows[3]['amount'])->toBe(300_000);
});

it('sans acompte, le devis non envoyé est à déposer et à payer', function () {
    $quote = Quote::factory()->create();
    $quote->forceFill(['total' => 50_000])->saveQuietly();

    $rows = QuotePdf::quoteTracking($quote->refresh())['rows'];

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['deposited_at'])->toBeNull()
        ->and($rows[0]['payable'])->toBeTrue()
        ->and($rows[0]['paid'])->toBeFalse();
});

it('suit une facture acquittée et affiche les cases cochées en noir et blanc', function () {
    $invoice = Invoice::factory()->create();
    $invoice->forceFill(['number' => 'FAC-2026-0001', 'status' => 'paid', 'total' => 97_200, 'paid_at' => '2026-11-25'])->saveQuietly();
    $invoice->emails()->create(['to' => ['client@example.com'], 'subject' => 'Facture', 'sent_at' => '2026-11-21 09:00']);

    $tracking = QuotePdf::invoiceTracking($invoice->refresh());
    $row = $tracking['rows'][0];
    expect($tracking['type'])->toBe('Facture')
        ->and($row['deposited_at']->toDateString())->toBe('2026-11-21')
        ->and($row['paid'])->toBeTrue()->and($row['paid_at']->toDateString())->toBe('2026-11-25');

    $html = view('pdf.partials.tracking', ['tracking' => $tracking, 'currency' => 'XOF'])->render();
    expect($html)->toContain('Facture #FAC-2026-0001')->toContain('Déposé')->toContain('Payé')
        ->toContain('21/11/2026')->toContain('25/11/2026')->toContain('97 200');
});

it('reprend tout le devis en noir et blanc sur la page de suivi : sections, lignes, totaux, à faire et observations', function () {
    $quote = Quote::factory()->create(['title' => 'Remplacement d\'un moniteur']);
    $section = $quote->sections()->create(['title' => 'Vidéo surveillance', 'is_visible' => true]);
    $section->lines()->create(['designation' => 'Moniteur 22 pouces', 'quantity' => 2, 'unit_cost' => 50_000, 'coefficient' => 1.2]);
    $quote->sections()->create(['title' => 'Section masquée', 'is_visible' => false]);
    $quote->recalculate();

    $tracking = QuotePdf::quoteTracking($quote->refresh());
    expect($tracking['sections'])->toHaveCount(1)
        ->and($tracking['sections'][0]['lines'][0]['total'])->toBe(120_000)
        ->and(collect($tracking['totals'])->firstWhere('grand', true)['label'])->toBe('Total TTC');

    $html = view('pdf.partials.tracking', ['tracking' => $tracking, 'currency' => 'XOF'])->render();
    expect($html)->toContain('Devis #'.$quote->number)->toContain('Vidéo surveillance')->toContain('Moniteur 22 pouces')->toContain('120 000')
        ->toContain('Total TTC')->toContain('Déposé')->toContain('Observations')
        ->not->toContain('Section masquée');
});

it('n\'ajoute pas la page de suivi sans données de suivi', function () {
    expect(trim(view('pdf.partials.tracking', ['tracking' => null, 'currency' => 'XOF'])->render()))->toBe('');
});

it('liste les documents joints sous le devis', function () {
    $quote = Quote::factory()->create();
    $quote->documents()->create(['name' => 'Bon de commande CBAO', 'path' => 'documents/bc.pdf', 'mime_type' => 'application/pdf', 'size' => 1200]);
    $quote->documents()->create(['name' => 'Plan RDC', 'path' => 'documents/plan.dwg', 'mime_type' => 'application/octet-stream', 'size' => 5000]);

    $render = fn (Quote $q) => view('pdf.quote', [
        'company' => \App\Models\Company::current(), 'currency' => 'XOF', 'logo' => null,
        'quote' => $q->load(['client.phones', 'client.emails', 'project', 'bankAccount', 'sections.lines', 'deposits',
            'documents' => fn ($d) => $d->reorder()->orderBy('created_at')->orderBy('id')]),
        'neutral' => false, 'signature' => null, 'stamp' => null, 'tracking' => null,
    ])->render();

    $html = $render($quote);
    expect($html)->toContain('Documents joints')->toContain('Bon de commande CBAO')->toContain('Plan RDC')->toContain('DWG');
    expect(strpos($html, 'Bon de commande CBAO'))->toBeLessThan(strpos($html, 'Plan RDC'));

    expect($render(Quote::factory()->create()))->not->toContain('Documents joints');
    // Pas de cadre « Bon pour accord » à signer par le client
    expect($html)->not->toContain('Bon pour accord');
});
