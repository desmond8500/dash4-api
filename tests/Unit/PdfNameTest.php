<?php

use App\Support\PdfName;

it('nomme un PDF « Client - Objet - Référence », sans morceaux vides ni caractères interdits', function () {
    expect(PdfName::make(['Hôtel Teranga', 'Vidéosurveillance', 'DEV-2026-0001']))->toBe('Hôtel Teranga - Vidéosurveillance - DEV-2026-0001.pdf')
        ->and(PdfName::make(['Proposition technique', 'SARL A/B', 'Alarme : RDC', null]))->toBe('Proposition technique - SARL A B - Alarme RDC.pdf')
        ->and(PdfName::make([null, '', '  ']))->toBe('Document.pdf')
        ->and(PdfName::make(['Client', 'Objet'], 'csv'))->toBe('Client - Objet.csv')
        ->and(PdfName::make(['Moreno Vallet S.A.', 'Maintenance', '2026-11-19']))->toBe('Moreno Vallet S.A. - Maintenance - 2026-11-19.pdf');
});

it('raccourcit un objet trop long', function () {
    $name = PdfName::make(['Client', str_repeat('Très long objet ', 20), 'DEV-1']);

    expect(mb_strlen($name))->toBeLessThan(110)->and($name)->toContain('…')->toEndWith(' - DEV-1.pdf');
});

it('nomme un rapport « Date - Type de rapport - Nom du projet »', function () {
    $date = new DateTimeImmutable('2026-12-09');

    expect(PdfName::report($date, 'PV de réception', 'Résidence Les Almadies'))->toBe('2026-12-09 - PV de réception - Résidence Les Almadies.pdf')
        ->and(PdfName::report($date, 'DOE', null, '', 'Chantier A/B'))->toBe('2026-12-09 - DOE - Chantier A B.pdf')
        ->and(PdfName::report(null, 'CV', 'Awa Ndiaye'))->toBe(now()->format('Y-m-d').' - CV - Awa Ndiaye.pdf');
});
