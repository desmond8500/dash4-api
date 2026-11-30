<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\PrinterResource;
use App\Http\Resources\PrintJobResource;
use App\Mail\PrintMail;
use App\Models\Company;
use App\Models\Document;
use App\Models\Printer;
use App\Models\PrintJob;
use App\Support\Attachable;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Testing\Fakes\MailFake;
use Illuminate\Validation\Rule;

/**
 * Imprimantes réseau : liste (qui peut imprimer ou scanner), réglages (`printing.manage`),
 * impression par e-mail d'un fichier envoyé par l'appli (PDF généré) ou d'un document d'une fiche.
 * L'impression directe sur une imprimante du réseau local se fait dans le navigateur (fenêtre d'impression).
 */
class PrinterController extends Controller
{
    /** Formats imprimables par e-mail. */
    public const PRINTABLE = ['pdf', 'jpg', 'jpeg', 'png', 'tif', 'tiff', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt'];

    public const MAX_BYTES = 20 * 1024 * 1024;

    public const MAX_COPIES = 10;

    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();
        abort_unless($user->canAny(['printing.print', 'printing.scan', 'printing.manage']), 403, "Vous n'avez pas accès aux imprimantes.");

        return PrinterResource::collection(
            Printer::query()
                ->unless($user->can('printing.manage'), fn ($q) => $q->where('is_active', true))
                ->orderByDesc('is_default')->orderBy('name')->get()
        );
    }

    public function store(Request $request): JsonResponse
    {
        $this->ensureManage($request);
        $printer = new Printer($this->validated($request));
        $printer->created_by = $request->user()->id;
        $printer->save();

        return (new PrinterResource($printer))->response()->setStatusCode(201);
    }

    public function update(Request $request, Printer $printer): PrinterResource
    {
        $this->ensureManage($request);
        $printer->update($this->validated($request, $printer));

        return new PrinterResource($printer->refresh());
    }

    public function destroy(Request $request, Printer $printer): JsonResponse
    {
        $this->ensureManage($request);
        $printer->delete();

        return response()->json(['message' => 'Imprimante supprimée.']);
    }

    /**
     * POST /api/v1/printers/{printer}/print — multipart : `file` (PDF généré par l'appli…) ou `document_id`
     * (document d'une fiche, avec les droits de la fiche), `copies` (1 à 10), `name` facultatif.
     */
    public function print(Request $request, Printer $printer): JsonResponse
    {
        abort_unless($request->user()->can('printing.print'), 403, "Vous n'avez pas le droit d'imprimer.");
        $data = $request->validate([
            'file' => ['required_without:document_id', 'file', 'max:'.(self::MAX_BYTES / 1024), 'extensions:'.implode(',', self::PRINTABLE)],
            'document_id' => ['required_without:file', 'integer', Rule::exists('documents', 'id')->whereNull('deleted_at')],
            'copies' => ['sometimes', 'integer', 'min:1', 'max:'.self::MAX_COPIES],
            'name' => ['sometimes', 'nullable', 'string', 'max:200'],
        ], ['file.required_without' => 'Choisissez le fichier à imprimer.'], ['file' => 'fichier', 'copies' => 'nombre d\'exemplaires', 'name' => 'nom']);

        $document = null;
        if (isset($data['document_id'])) {
            $document = Document::query()->findOrFail($data['document_id']);
            Attachable::authorizeView($request->user(), $document->documentable()->withTrashed()->firstOrFail());
            abort_unless(Storage::disk(Document::DISK)->exists($document->path), 404, 'Fichier introuvable.');
            $content = Storage::disk(Document::DISK)->get($document->path);
            $name = $document->name;
            $mime = $document->mime_type ?? 'application/octet-stream';
        } else {
            $file = $data['file'];
            $content = (string) file_get_contents($file->getRealPath());
            $name = $file->getClientOriginalName() ?: 'document.pdf';
            $mime = $file->getMimeType() ?? 'application/pdf';
        }
        $name = trim((string) ($data['name'] ?? '')) !== '' ? $this->withExtension($data['name'], $name) : $name;

        $job = $this->send($printer, $name, (string) $content, $mime, (int) ($data['copies'] ?? 1), $request->user()->id, $document?->id);

        return (new PrintJobResource($job->load(['printer', 'creator:id,firstname,lastname'])))
            ->additional(['message' => "Impression envoyée à {$printer->name}."])
            ->response()->setStatusCode(201);
    }

    /** POST /api/v1/printers/{printer}/test — page d'essai, pour vérifier l'impression par e-mail. */
    public function test(Request $request, Printer $printer): JsonResponse
    {
        $this->ensureManage($request);
        $company = Company::current();
        $html = '<html><body style="font-family: DejaVu Sans, sans-serif; padding: 40px">'
            .'<h1>Page d\'essai Dash4</h1>'
            .'<p>Imprimante : <strong>'.e($printer->name).'</strong>'.($printer->location ? ' ('.e($printer->location).')' : '').'</p>'
            .'<p>Envoyée le '.now()->format('d/m/Y à H:i').' par '.e($request->user()->full_name).'.</p>'
            .($company?->name ? '<p>'.e($company->name).'</p>' : '')
            .'<p>Si vous lisez cette page, l\'impression depuis Dash4 fonctionne.</p></body></html>';
        $pdf = Pdf::loadHTML($html)->output();

        $job = $this->send($printer, 'Page d\'essai Dash4.pdf', $pdf, 'application/pdf', 1, $request->user()->id);

        return (new PrintJobResource($job->load(['printer', 'creator:id,firstname,lastname'])))
            ->additional(['message' => "Page d'essai envoyée à {$printer->name}."])
            ->response()->setStatusCode(201);
    }

    /** GET /api/v1/print-jobs — 50 dernières impressions ; `printing.manage` voit celles de tout le monde. */
    public function jobs(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();
        abort_unless($user->canAny(['printing.print', 'printing.manage']), 403, "Vous n'avez pas accès aux impressions.");

        return PrintJobResource::collection(
            PrintJob::query()->with(['printer', 'creator:id,firstname,lastname'])
                ->unless($user->can('printing.manage'), fn ($q) => $q->where('created_by', $user->id))
                ->when($request->filled('printer_id'), fn ($q) => $q->where('printer_id', $request->integer('printer_id')))
                ->latest()->orderByDesc('id')->limit(50)->get()
        );
    }

    private function send(Printer $printer, string $name, string $content, string $mime, int $copies, int $userId, ?int $documentId = null): PrintJob
    {
        abort_unless($printer->is_active, 422, 'Cette imprimante est désactivée.');
        abort_unless($printer->canPrintByEmail(), 422, "Cette imprimante n'a pas d'adresse d'impression par e-mail : imprimez depuis votre poste.");
        abort_if(strlen($content) * $copies > self::MAX_BYTES, 422, 'Fichier trop lourd pour ce nombre d\'exemplaires (20 Mo au plus par envoi).');
        abort_if(
            config('mail.default') === 'log' && ! Mail::getFacadeRoot() instanceof MailFake,
            503,
            "L'envoi des e-mails n'est pas configuré sur le serveur (MAIL_MAILER=log) : impossible d'imprimer par e-mail. Imprimez depuis votre poste.",
        );

        $job = new PrintJob([
            'printer_id' => $printer->id, 'document_id' => $documentId, 'name' => mb_substr($name, 0, 255),
            'copies' => $copies, 'size' => strlen($content), 'status' => 'sent',
        ]);
        $job->created_by = $userId;
        try {
            Mail::to($printer->print_email)->send(new PrintMail($name, $content, $mime, $copies));
        } catch (\Throwable $e) {
            Log::warning("Impression impossible sur {$printer->name}", ['error' => $e->getMessage()]);
            $job->forceFill(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500)])->save();
            abort(502, "L'impression n'a pas pu être envoyée à {$printer->name} : le serveur d'e-mails l'a refusée.");
        }
        $job->save();

        return $job;
    }

    private function withExtension(string $name, string $original): string
    {
        $ext = pathinfo($original, PATHINFO_EXTENSION);

        return $ext !== '' && strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== strtolower($ext) ? "{$name}.{$ext}" : $name;
    }

    private function ensureManage(Request $request): void
    {
        abort_unless($request->user()->can('printing.manage'), 403, "Vous n'avez pas le droit de régler les imprimantes.");
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Printer $printer = null): array
    {
        $required = $printer ? 'sometimes' : 'required';

        return $request->validate([
            'name' => [$required, 'string', 'max:255'],
            'location' => ['sometimes', 'nullable', 'string', 'max:255'],
            'model' => ['sometimes', 'nullable', 'string', 'max:255'],
            'network_address' => ['sometimes', 'nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9.\-:\[\]]+$/'],
            'print_email' => ['sometimes', 'nullable', 'email:filter', 'max:255'],
            'scan_sender' => ['sometimes', 'nullable', 'email:filter', 'max:255'],
            'scan_folder' => ['sometimes', 'nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9_\-]+$/',
                Rule::unique('printers', 'scan_folder')->ignore($printer?->id)->whereNull('deleted_at')],
            'is_default' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ], [
            'network_address.regex' => 'Indiquez une adresse IP ou un nom réseau, sans http:// (ex. 192.168.1.50).',
            'scan_folder.regex' => 'Le dossier ne peut contenir que des lettres, chiffres, tirets et soulignés.',
        ], [
            'name' => 'nom', 'location' => 'emplacement', 'model' => 'modèle', 'network_address' => 'adresse réseau',
            'print_email' => 'adresse d\'impression', 'scan_sender' => 'adresse d\'expédition des scans', 'scan_folder' => 'dossier des scans',
        ]);
    }
}
