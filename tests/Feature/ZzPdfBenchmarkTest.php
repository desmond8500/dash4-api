<?php

/*
 * Mesure du temps de génération des PDF (branche temporaire « mesure-pdf », jamais fusionnée).
 * Résultats dans storage/framework/testing/pdf-samples/mesure-pdf.md (artefact de la CI) et dans la sortie.
 */

use App\Models\Document;
use App\Models\Journal;
use App\Models\Plan;
use App\Models\Project;
use App\Models\Quote;
use App\Support\QuotePdf;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

/** Photo « réaliste » (dégradés, formes, grain) en JPEG. */
function benchPhoto(int $w, int $h, int $quality = 85, int $seed = 42): string
{
    $sw = intdiv($w, 3);
    $sh = intdiv($h, 3);
    $small = imagecreatetruecolor($sw, $sh);
    for ($y = 0; $y < $sh; $y++) {
        $c = imagecolorallocate($small, 60 + intdiv(120 * $y, $sh), 90 + intdiv(80 * $y, $sh), 140 - intdiv(60 * $y, $sh));
        imageline($small, 0, $y, $sw, $y, $c);
    }
    mt_srand($seed);
    for ($i = 0; $i < 400; $i++) {
        $c = imagecolorallocatealpha($small, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255), mt_rand(40, 100));
        imagefilledellipse($small, mt_rand(0, $sw), mt_rand(0, $sh), mt_rand(10, intdiv($sw, 3)), mt_rand(10, intdiv($sh, 3)), $c);
    }
    $img = imagecreatetruecolor($w, $h);
    imagecopyresampled($img, $small, 0, 0, 0, 0, $w, $h, $sw, $sh);
    for ($i = 0; $i < intdiv($w * $h, 6); $i++) {
        $x = mt_rand(0, $w - 1);
        $y = mt_rand(0, $h - 1);
        $v = mt_rand(0, 255);
        imagesetpixel($img, $x, $y, imagecolorallocate($img, $v, $v, $v));
    }
    ob_start();
    imagejpeg($img, null, $quality);

    return (string) ob_get_clean();
}

function benchPlanPng(int $w, int $h): string
{
    $img = imagecreatetruecolor($w, $h);
    imagefill($img, 0, 0, imagecolorallocate($img, 255, 255, 255));
    $ink = imagecolorallocate($img, 30, 30, 30);
    mt_srand(7);
    imagesetthickness($img, 3);
    for ($i = 0; $i < 900; $i++) {
        $x = mt_rand(0, $w);
        $y = mt_rand(0, $h);
        mt_rand(0, 1) ? imageline($img, $x, $y, $x + mt_rand(50, 800), $y, $ink) : imageline($img, $x, $y, $x, $y + mt_rand(50, 800), $ink);
    }
    for ($i = 0; $i < 300; $i++) {
        imagestring($img, 5, mt_rand(0, $w), mt_rand(0, $h), 'Bureau '.mt_rand(100, 999), $ink);
    }
    ob_start();
    imagepng($img, null, 6);

    return (string) ob_get_clean();
}

/** @return array{ms: float, mem: float, size: int} — médiane de $runs essais */
function benchRun(callable $make, int $runs = 3): array
{
    $times = [];
    $mem = 0;
    $size = 0;
    for ($i = 0; $i < $runs; $i++) {
        gc_collect_cycles();
        memory_reset_peak_usage();
        $base = memory_get_usage();
        $t = hrtime(true);
        $out = $make()->output();
        $times[] = (hrtime(true) - $t) / 1e6;
        $mem = max($mem, (memory_get_peak_usage() - $base) / 1048576);
        $size = strlen($out);
        unset($out);
    }
    sort($times);

    return ['ms' => $times[intdiv(count($times), 2)], 'mem' => $mem, 'size' => $size];
}

it('mesure le temps de génération des PDF', function () {
    Storage::fake('local');
    Storage::fake('public');
    ini_set('memory_limit', '2048M');
    $rows = [];
    $add = function (string $label, string $detail, array $r) use (&$rows) {
        $rows[] = sprintf('| %s | %s | %s s | %d Mo | %s Mo |', $label, $detail, number_format($r['ms'] / 1000, 2, ',', ' '), (int) round($r['mem']), number_format($r['size'] / 1048576, 1, ',', ' '));
        fwrite(STDOUT, end($rows)."\n");
    };

    Model::unguarded(function () use ($add) {
        // Devis : 20 et 200 lignes
        foreach ([[2, 10], [10, 20]] as [$sections, $lines]) {
            $quote = Quote::factory()->create();
            for ($s = 0; $s < $sections; $s++) {
                $section = $quote->sections()->create(['title' => "Lot $s", 'position' => $s, 'is_visible' => true]);
                for ($l = 0; $l < $lines; $l++) {
                    $section->lines()->create(['position' => $l, 'designation' => "Caméra dôme IP 4 MP vision nocturne 30 m, objectif 2,8 mm — article $l", 'reference' => "DS-2CD$l", 'category' => 'device', 'unit' => 'u', 'quantity' => 3, 'unit_cost' => 45000, 'coefficient' => 1.3]);
                }
            }
            $add('Devis', ($sections * $lines).' lignes', benchRun(fn () => QuotePdf::quote($quote->fresh())));
        }

        // Rapports d'intervention : 30 photos (9 + 9 dans deux sections, 12 générales)
        // Photos toutes différentes (Dompdf réutilise une image identique) ; même photo réduite d'avance pour comparer
        $bigs = [];
        $smalls = [];
        for ($k = 0; $k < 30; $k++) {
            $bigs[] = benchPhoto(4032, 3024, 85, 100 + $k);
            $smalls[] = \App\Support\PdfImage::normalize($bigs[$k], 'image/jpeg');
        }
        $t = hrtime(true);
        \App\Support\PdfImage::normalize($bigs[0], 'image/jpeg');
        $add('Réduction d\'une photo', '12 Mpx → 1600 px (GD), sans PDF', ['ms' => (hrtime(true) - $t) / 1e6, 'mem' => 0, 'size' => strlen($smalls[0])]);
        foreach ([['12 Mpx (téléphone)', $bigs], ['déjà réduites à 1600 px', $smalls]] as [$label, $set]) {
            $bytes = $set[0];
            $journal = Journal::factory()->create();
            $k = 0;
            $attach = function ($model, int $n) use ($label, $set, &$k) {
                for ($i = 0; $i < $n; $i++) {
                    $bytes = $set[$k++];
                    $path = 'documents/'.md5($label.$k).'.jpg';
                    Storage::disk(Document::DISK)->put($path, $bytes);
                    $model->documents()->create(['name' => "photo$i.jpg", 'path' => $path, 'mime_type' => 'image/jpeg', 'size' => strlen($bytes)]);
                }
            };
            foreach ([0, 1] as $s) {
                $attach($journal->sections()->create(['position' => $s, 'title' => "Section $s", 'body' => 'Travaux réalisés.']), 9);
            }
            $attach($journal, 12);
            $add("Rapport d'intervention", '30 photos '.$label.', '.number_format(strlen($bytes) / 1048576, 1, ',', ' ').' Mo chacune', benchRun(fn () => QuotePdf::journal($journal->fresh())));
        }

        // Plan : une image A1 scannée, puis DOE (50 équipements, 5 plans)
        $planBytes = benchPlanPng(7000, 4950);
        $project = Project::factory()->create();
        $building = $project->buildings()->create(['name' => 'Bâtiment A', 'position' => 0]);
        $plans = [];
        for ($p = 0; $p < 5; $p++) {
            $path = "plans/plan$p.png";
            Storage::disk(Plan::DISK)->put($path, $p === 0 ? $planBytes : benchPlanPng(7000 - 10 * $p, 4950));
            $plans[] = $project->plans()->create(['building_id' => $building->id, 'name' => "Plan R+$p", 'path' => $path, 'mime' => 'image/png', 'kind' => 'image', 'size' => strlen($planBytes), 'position' => $p]);
        }
        $system = $project->installedSystems()->create(['building_id' => $building->id, 'name' => 'Vidéosurveillance', 'position' => 0]);
        for ($e = 0; $e < 50; $e++) {
            $system->equipment()->create(['name' => "Caméra $e", 'type' => 'Dôme', 'model' => 'DS-2CD2143', 'serial_number' => "SN$e", 'quantity' => 1, 'position' => $e]);
        }
        $add('Plan', 'image 7000×4950 px, '.number_format(strlen($planBytes) / 1048576, 1, ',', ' ').' Mo', benchRun(fn () => QuotePdf::plan($plans[0]->fresh())));
        $add('DOE', '50 équipements, 5 plans images', benchRun(fn () => QuotePdf::doe($project->fresh()), 1));
    });

    $md = "# Mesure des PDF (Dompdf) — runner GitHub, PHP ".PHP_VERSION."\n\n| Document | Contenu | Temps (médiane) | Mémoire en plus (pic) | Taille du PDF |\n|---|---|---|---|---|\n".implode("\n", $rows)."\n";
    $dir = storage_path('framework/testing/pdf-samples');
    @mkdir($dir, 0777, true);
    file_put_contents("$dir/mesure-pdf.md", $md);
    fwrite(STDOUT, "\n$md");
    expect($rows)->not->toBeEmpty();
})->group('benchmark');
