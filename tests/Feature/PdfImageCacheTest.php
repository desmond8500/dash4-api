<?php

use App\Models\Document;
use App\Models\Quote;
use App\Support\Backup\Backups;
use App\Support\PdfImage;
use App\Support\QuotePdf;
use Illuminate\Support\Facades\Storage;

function cacheJpeg(int $w, int $h): string
{
    $im = imagecreatetruecolor($w, $h);
    imagefilledrectangle($im, 0, 0, intdiv($w, 2), intdiv($h, 2), 0x3366CC);
    ob_start();
    imagejpeg($im, null, 90);

    return (string) ob_get_clean();
}

it('prépare une photo une seule fois pour les PDF et la refait si le fichier change', function () {
    Storage::fake('local');
    Storage::disk('local')->put('documents/a.jpg', cacheJpeg(4000, 3000));

    [$bytes, $mime] = PdfImage::cached('local', 'documents/a.jpg');
    expect($mime)->toBe('image/jpeg')->and(array_slice(getimagesizefromstring($bytes), 0, 2))->toBe([1600, 1200]);
    $files = Storage::disk('local')->allFiles(PdfImage::CACHE_DIR);
    expect($files)->toHaveCount(1);

    // Deuxième appel : lu dans le cache (même fichier, rien de nouveau)
    expect(PdfImage::cached('local', 'documents/a.jpg')[0])->toBe($bytes)
        ->and(Storage::disk('local')->allFiles(PdfImage::CACHE_DIR))->toBe($files);

    // Fichier remplacé : nouvelle version, l'ancienne est effacée
    Storage::disk('local')->put('documents/a.jpg', cacheJpeg(3000, 4000));
    expect(array_slice(getimagesizefromstring(PdfImage::cached('local', 'documents/a.jpg')[0]), 0, 2))->toBe([1200, 1600])
        ->and(Storage::disk('local')->allFiles(PdfImage::CACHE_DIR))->toHaveCount(1)->not->toBe($files);

    // Petite photo droite : gardée telle quelle (simple marque dans le cache), fichier absent : null
    $small = cacheJpeg(800, 600);
    Storage::disk('local')->put('documents/b.jpg', $small);
    expect(PdfImage::cached('local', 'documents/b.jpg'))->toBe([$small, 'image/jpeg'])
        ->and(PdfImage::cached('local', 'documents/b.jpg'))->toBe([$small, 'image/jpeg'])
        ->and(PdfImage::cached('local', 'documents/absent.jpg'))->toBeNull()
        ->and(QuotePdf::dataUri('local', 'documents/b.jpg'))->toBe('data:image/jpeg;base64,'.base64_encode($small));

    PdfImage::forget('local', 'documents/a.jpg');
    expect(Storage::disk('local')->allFiles(PdfImage::CACHE_DIR))->toHaveCount(1); // reste celle de b.jpg
})->skip(fn () => ! function_exists('imagecreatefromstring'), 'GD absent');

it('réduit les grands plans PNG à 3500 px en gardant la transparence', function () {
    $im = imagecreatetruecolor(5000, 2500);
    imagesavealpha($im, true);
    imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127));
    ob_start();
    imagepng($im);
    $png = (string) ob_get_clean();

    $small = PdfImage::shrinkPng($png, PdfImage::PLAN_SIDE);
    $out = imagecreatefromstring($small);
    expect(array_slice(getimagesizefromstring($small), 0, 2))->toBe([3500, 1750])
        ->and((imagecolorat($out, 10, 10) >> 24) & 0x7F)->toBe(127)
        ->and(PdfImage::shrinkPng($small, PdfImage::PLAN_SIDE))->toBeNull()
        ->and(PdfImage::prepare($png, 'image/png', PdfImage::PLAN_SIDE)[1])->toBe('image/png');

    // Plans : PNG posé sur fond blanc, en JPEG (DomPDF l'intègre sans le décoder)
    [$jpeg, $mime] = PdfImage::prepare($png, 'image/png', PdfImage::PLAN_SIDE, true);
    $flat = imagecreatefromstring($jpeg);
    expect($mime)->toBe('image/jpeg')
        ->and(array_slice(getimagesizefromstring($jpeg), 0, 2))->toBe([3500, 1750])
        ->and(imagecolorat($flat, 10, 10) & 0xFF)->toBeGreaterThan(245);
})->skip(fn () => ! function_exists('imagecreatefromstring'), 'GD absent');

it('prépare la photo dès l\'envoi et oublie le cache à la suppression définitive', function () {
    Storage::fake('local');
    $journal = \App\Models\Journal::factory()->create();
    Storage::disk('local')->put('documents/c.jpg', cacheJpeg(4000, 3000));
    $doc = $journal->documents()->create(['name' => 'c.jpg', 'path' => 'documents/c.jpg', 'mime_type' => 'image/jpeg', 'size' => 1]);
    expect(Storage::disk('local')->allFiles(PdfImage::CACHE_DIR))->toHaveCount(1);

    $doc->forceDelete();
    expect(Storage::disk('local')->allFiles(PdfImage::CACHE_DIR))->toBeEmpty();

    // Le cache n'est ni sauvegardé ni copié sur les serveurs de secours
    expect(Backups::isSyncableFile('local', PdfImage::CACHE_DIR.'/x/1600-1-1.jpg'))->toBeFalse()
        ->and(Backups::isSyncableFile('local', 'documents/c.jpg'))->toBeTrue();
})->skip(fn () => ! function_exists('imagecreatefromstring'), 'GD absent');

it('n\'inclut que les caractères utilisés des polices (PDF léger)', function () {
    $quote = Quote::factory()->create();
    $section = $quote->sections()->create(['title' => 'Lot 1', 'position' => 0, 'is_visible' => true]);
    $section->lines()->create(['position' => 0, 'designation' => 'Caméra dôme IP 4 MP', 'category' => 'device', 'unit' => 'u', 'quantity' => 2, 'unit_cost' => 45000, 'coefficient' => 1.3]);
    $pdf = QuotePdf::quote($quote->fresh())->output();

    expect(substr($pdf, 0, 4))->toBe('%PDF')->and(strlen($pdf))->toBeLessThan(600 * 1024);
});
