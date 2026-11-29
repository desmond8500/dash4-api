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
