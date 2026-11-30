<?php

use App\Mail\PrintMail;
use App\Models\Document;
use App\Models\Journal;
use App\Models\Printer;
use App\Models\PrintJob;
use App\Models\Project;
use App\Models\Quote;
use App\Models\Scan;
use App\Support\Inbox\MailboxSource;
use App\Support\Scans\ScanImporter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

/** Boîte « scan vers e-mail » de test : messages bruts, et ceux marqués lus. */
class FakeScanMailbox implements MailboxSource
{
    public array $seen = [];

    public function __construct(public array $messages) {}

    public function unread(int $limit): iterable
    {
        foreach (array_slice($this->messages, 0, $limit, true) as $id => $raw) {
            yield $id => $raw;
        }
    }

    public function markSeen(int|string $id): void
    {
        $this->seen[] = $id;
    }

    public function close(): void {}
}

function scanEmail(string $from, string $id, array $files): string
{
    $parts = "--S\r\nContent-Type: text/plain; charset=utf-8\r\n\r\nDocument numérisé.\r\n";
    foreach ($files as $name => [$mime, $content]) {
        $parts .= "--S\r\nContent-Type: {$mime}\r\nContent-Disposition: attachment; filename=\"{$name}\"\r\nContent-Transfer-Encoding: base64\r\n\r\n".base64_encode($content)."\r\n";
    }

    return "From: {$from}\r\nTo: scans@yonkou.info\r\nSubject: Scan du copieur\r\nMessage-ID: <{$id}>\r\nDate: Mon, 30 Nov 2026 09:00:00 +0000\r\n"
        ."Content-Type: multipart/mixed; boundary=\"S\"\r\n\r\n{$parts}--S--\r\n";
}

beforeEach(function () {
    Storage::fake('local');
    config(['dash4.scans.drop_path' => null, 'dash4.scans.host' => null, 'dash4.scans.username' => null]);
});

it('importe les scans reçus par e-mail une seule fois et reconnaît l\'imprimante par son adresse', function () {
    $printer = Printer::create(['name' => 'Copieur accueil', 'scan_sender' => 'Copieur@Bureau.sn']);
    $box = new FakeScanMailbox([
        1 => scanEmail('copieur@bureau.sn', 's1@bureau.sn', ['scan001.pdf' => ['application/pdf', '%PDF-1.4 a'], 'logo.txt' => ['text/plain', 'x']]),
        2 => scanEmail('inconnu@gmail.com', 's2@gmail.com', ['photo.jpg' => ['image/jpeg', 'JPEG b']]),
    ]);

    expect(ScanImporter::run($box))->toMatchArray(['imported' => 2, 'skipped' => 0, 'failed' => 0])->and($box->seen)->toBe([1, 2]);
    // Même fichier renvoyé : pas de doublon, même après suppression du scan
    Scan::where('name', 'scan001.pdf')->first()->delete();
    expect(ScanImporter::run(new FakeScanMailbox([3 => scanEmail('copieur@bureau.sn', 's3@bureau.sn', ['scan001.pdf' => ['application/pdf', '%PDF-1.4 a']])])))
        ->toMatchArray(['imported' => 0, 'skipped' => 1]);

    $jpg = Scan::where('name', 'photo.jpg')->first();
    expect($jpg->printer_id)->toBeNull()->and($jpg->source)->toBe('email')->and($jpg->status)->toBe('new');
    expect(Scan::withTrashed()->where('name', 'scan001.pdf')->value('printer_id'))->toBe($printer->id);
    expect(Scan::count())->toBe(1);
});

it('importe les fichiers déposés dans le dossier FTP, par sous-dossier d\'imprimante, et les retire du dossier', function () {
    $root = sys_get_temp_dir().'/dash4-scans-'.uniqid();
    mkdir("{$root}/etage1", 0777, true);
    $printer = Printer::create(['name' => 'Étage 1', 'scan_folder' => 'etage1']);
    $old = time() - 120;
    file_put_contents("{$root}/accueil.pdf", '%PDF a');
    touch("{$root}/accueil.pdf", $old);
    file_put_contents("{$root}/etage1/plan.tif", 'TIFF b');
    touch("{$root}/etage1/plan.tif", $old);
    file_put_contents("{$root}/en-cours.pdf", '%PDF c'); // encore en cours d'envoi
    file_put_contents("{$root}/notes.exe", 'MZ');
    touch("{$root}/notes.exe", $old);
    config(['dash4.scans.drop_path' => $root]);

    expect(ScanImporter::run())->toMatchArray(['imported' => 2, 'failed' => 0, 'errors' => []]);
    expect(file_exists("{$root}/accueil.pdf"))->toBeFalse()
        ->and(file_exists("{$root}/en-cours.pdf"))->toBeTrue()
        ->and(file_exists("{$root}/notes.exe"))->toBeTrue();
    $tif = Scan::where('name', 'plan.tif')->first();
    expect($tif->printer_id)->toBe($printer->id)->and($tif->mime_type)->toBe('image/tiff')->and($tif->source)->toBe('folder');
    Storage::disk('local')->assertExists($tif->path);
});

it('rattache un scan à un projet, un journal ou un devis : il devient un document de la fiche', function () {
    $admin = userWithRole('admin');
    Sanctum::actingAs($admin);
    $project = Project::factory()->create();
    $journal = Journal::factory()->create();
    $quote = Quote::factory()->create();
    $make = fn (string $c) => ScanImporter::store($c, 'scan.pdf', 'application/pdf', 'upload');
    [$a, $b, $c] = [$make('%PDF 1'), $make('%PDF 2'), $make('%PDF 3')];

    $this->postJson("/api/v1/scans/{$a->id}/attach", ['type' => 'projects', 'id' => $project->id, 'name' => 'PV de réception'])
        ->assertCreated()
        ->assertJsonPath('data.scan.status.value', 'attached')
        ->assertJsonPath('data.scan.attached_to', ['type' => 'projects', 'id' => $project->id, 'label' => $project->name])
        ->assertJsonPath('data.document.name', 'PV de réception.pdf');
    $this->postJson("/api/v1/scans/{$b->id}/attach", ['type' => 'journals', 'id' => $journal->id])->assertCreated();
    $this->postJson("/api/v1/scans/{$c->id}/attach", ['type' => 'quotes', 'id' => $quote->id])->assertCreated();

    $document = $project->documents()->first();
    expect($document->created_by)->toBe($admin->id);
    Storage::disk('local')->assertExists($document->path);
    expect($journal->documents()->count())->toBe(1)->and($quote->documents()->count())->toBe(1);

    // Déjà rattaché : ni second rattachement, ni suppression
    $this->postJson("/api/v1/scans/{$a->id}/attach", ['type' => 'quotes', 'id' => $quote->id])->assertStatus(422);
    $this->deleteJson("/api/v1/scans/{$a->id}")->assertStatus(422);
    // Le scan supprimé avant d'être classé emporte son fichier ; rattaché, le fichier reste au document
    $d = $make('%PDF 4');
    $this->deleteJson("/api/v1/scans/{$d->id}")->assertOk();
    Storage::disk('local')->assertMissing($d->path);
});

it('réserve les scans à printing.scan et vérifie le droit d\'ajouter sur la fiche', function () {
    $project = Project::factory()->create();
    $scan = ScanImporter::store('%PDF x', 'scan.pdf', 'application/pdf', 'email');

    Sanctum::actingAs(userWithRole('technician'));
    $this->getJson('/api/v1/scans')->assertForbidden();
    $this->getJson('/api/v1/printers')->assertForbidden();

    // Le comptable classe les scans mais ne modifie pas les projets
    Sanctum::actingAs(userWithRole('accountant'));
    $this->getJson('/api/v1/scans')->assertOk()->assertJsonPath('meta.new_count', 1)->assertJsonPath('data.0.file_path', "scans/{$scan->id}/file");
    $this->postJson("/api/v1/scans/{$scan->id}/attach", ['type' => 'projects', 'id' => $project->id])->assertForbidden();
    expect($scan->refresh()->status)->toBe('new');

    // Ignorer, puis remettre à classer
    $this->postJson("/api/v1/scans/{$scan->id}/ignore")->assertOk()->assertJsonPath('data.status.value', 'ignored');
    $this->postJson("/api/v1/scans/{$scan->id}/ignore", ['restore' => true])->assertOk()->assertJsonPath('data.status.value', 'new');
});

it('reçoit les scans envoyés depuis le poste, sans doublon', function () {
    Sanctum::actingAs(userWithRole('sales'));
    $file = UploadedFile::fake()->createWithContent('contrat signé.pdf', '%PDF signé');

    $first = $this->post('/api/v1/scans', ['files' => [$file]], ['Accept' => 'application/json'])->assertCreated()->json('data.0');
    expect($first['source']['value'])->toBe('upload')->and($first['name'])->toBe('contrat signé.pdf');
    $again = $this->post('/api/v1/scans', ['files' => [UploadedFile::fake()->createWithContent('copie.pdf', '%PDF signé')]], ['Accept' => 'application/json'])->assertCreated()->json('data.0');
    expect($again['id'])->toBe($first['id'])->and(Scan::count())->toBe(1);

    $this->post('/api/v1/scans', ['files' => [UploadedFile::fake()->create('virus.exe', 1)]], ['Accept' => 'application/json'])->assertStatus(422);
    $this->get("/api/v1/scans/{$first['id']}/file")->assertOk()->assertHeader('Content-Type', 'application/pdf');
});

it('règle les imprimantes avec printing.manage seulement ; une seule imprimante par défaut ; adresses cachées aux autres', function () {
    Sanctum::actingAs(userWithRole('project_manager'));
    $this->postJson('/api/v1/printers', ['name' => 'Copieur'])->assertForbidden();

    Sanctum::actingAs(userWithRole('admin'));
    $a = $this->postJson('/api/v1/printers', ['name' => 'Copieur accueil', 'print_email' => 'copieur@hpeprint.com', 'is_default' => true, 'network_address' => '192.168.1.50'])
        ->assertCreated()->assertJsonPath('data.can_print_by_email', true)->json('data.id');
    $this->postJson('/api/v1/printers', ['name' => 'Étage', 'is_default' => true, 'scan_folder' => 'etage'])->assertCreated();
    $this->postJson('/api/v1/printers', ['name' => 'Doublon', 'scan_folder' => 'etage'])->assertStatus(422)->assertJsonValidationErrors('scan_folder');
    $this->postJson('/api/v1/printers', ['name' => 'Mauvais', 'network_address' => 'http://192.168.1.9'])->assertStatus(422);
    expect(Printer::where('is_default', true)->pluck('name')->all())->toBe(['Étage'])
        ->and(Printer::find($a)->is_default)->toBeFalse();

    Sanctum::actingAs(userWithRole('sales'));
    $this->getJson('/api/v1/printers')->assertOk()->assertJsonCount(2, 'data')->assertJsonMissingPath('data.0.print_email');
});

it('imprime par e-mail : un fichier généré ou un document de fiche, avec le nombre d\'exemplaires, et garde la trace', function () {
    Mail::fake();
    $printer = Printer::create(['name' => 'Copieur', 'print_email' => 'copieur@hpeprint.com']);
    $sales = userWithRole('sales');
    Sanctum::actingAs($sales);

    $this->post("/api/v1/printers/{$printer->id}/print", [
        'file' => UploadedFile::fake()->createWithContent('Devis D-0042.pdf', '%PDF devis'),
        'copies' => 2,
    ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.status.value', 'sent')->assertJsonPath('data.copies', 2);
    Mail::assertSent(PrintMail::class, fn (PrintMail $m) => $m->hasTo('copieur@hpeprint.com') && count($m->attachments()) === 2 && $m->fileName === 'Devis D-0042.pdf');

    $project = Project::factory()->create();
    Storage::disk('local')->put('documents/projects/x.pdf', '%PDF plan');
    $document = new Document(['name' => 'Plan.pdf', 'path' => 'documents/projects/x.pdf', 'mime_type' => 'application/pdf', 'size' => 9]);
    $document->documentable()->associate($project);
    $document->created_by = $sales->id;
    $document->save();
    $this->postJson("/api/v1/printers/{$printer->id}/print", ['document_id' => $document->id])->assertCreated();
    expect(PrintJob::where('document_id', $document->id)->value('name'))->toBe('Plan.pdf')->and(PrintJob::count())->toBe(2);

    // Sans adresse d'impression : impression depuis le poste seulement
    $local = Printer::create(['name' => 'Laser bureau']);
    $this->postJson("/api/v1/printers/{$local->id}/print", ['document_id' => $document->id])->assertStatus(422);

    // Le technicien n'imprime pas depuis l'API
    Sanctum::actingAs(userWithRole('technician'));
    $this->postJson("/api/v1/printers/{$printer->id}/print", ['document_id' => $document->id])->assertForbidden();
    Mail::assertSentCount(2);
});

it('envoie une page d\'essai à l\'imprimante', function () {
    Mail::fake();
    $printer = Printer::create(['name' => 'Copieur', 'print_email' => 'copieur@hpeprint.com']);
    Sanctum::actingAs(userWithRole('admin'));

    $this->postJson("/api/v1/printers/{$printer->id}/test")->assertCreated()->assertJsonPath('data.name', "Page d'essai Dash4.pdf");
    Mail::assertSent(PrintMail::class, fn (PrintMail $m) => str_starts_with($m->data, '%PDF'));
});
