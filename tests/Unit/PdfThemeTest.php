<?php

use App\Support\PdfTheme;

/** Chaque type de PDF a sa propre couleur pour être reconnu d'un coup d'œil. */
it('donne une couleur différente à chaque type de document', function () {
    $colors = array_values(PdfTheme::COLORS);

    expect(array_unique($colors))->toHaveCount(count($colors))
        ->and(PdfTheme::for('quote')['main'])->not->toBe(PdfTheme::for('invoice')['main'])
        ->and(PdfTheme::for('invoice')['main'])->not->toBe(PdfTheme::for('deposit')['main'])
        ->and(PdfTheme::for('inconnu')['main'])->toBe(PdfTheme::DEFAULT);
});

it('dérive les teintes claires et foncées de la couleur du document', function () {
    expect(PdfTheme::mix('#000000', '#ffffff', 0.5))->toBe('#808080')
        ->and(PdfTheme::mix('#0a64e6', '#ffffff', 0))->toBe('#0a64e6')
        ->and(PdfTheme::for('credit_note'))->toHaveKeys(['main', 'light', 'pale', 'border', 'dark']);
});

it('suit la charte TYTO : devis vert, facture bleue, rapport orange, contrat violet, bordereau rouge, PV turquoise', function () {
    expect(PdfTheme::for('quote')['main'])->toBe('#1a7c4a')
        ->and(PdfTheme::for('invoice')['main'])->toBe('#0a64e6')
        ->and(PdfTheme::for('journal')['main'])->toBe('#ea580c')
        ->and(PdfTheme::for('contract')['main'])->toBe('#7c3aed')
        ->and(PdfTheme::for('delivery_note')['main'])->toBe('#dc2626')
        ->and(PdfTheme::for('reception_report')['main'])->toBe('#0e9f9a')
        ->and(PdfTheme::GOLD)->toBe('#c9a227');
});
