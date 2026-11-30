<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\DocumentResource;
use App\Http\Resources\ScanResource;
use App\Models\Document;
use App\Models\Scan;
use App\Support\Attachable;
use App\Support\Scans\ScanImporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Scans à classer (`printing.scan`) : documents envoyés par les imprimantes (e-mail, dossier FTP) ou depuis
 * le poste, à rattacher à une fiche (projet, journal d'intervention, devis…) où ils deviennent des documents.
 */
class ScanController extends Controller
{
    private const RELATIONS = ['printer', 'document', 'creator:id,firstname,lastname', 'handler:id,firstname,lastname'];

    /** GET /api/v1/scans — `status` (new par défaut, attached, ignored, all), `search`, `printer_id`. */
    public function index(Request $request): JsonResponse
    {
        $this->ensureAllowed($request);
        $status = $request->input('status', 'new');
        $page = Scan::query()->with(self::RELATIONS)
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->when($request->filled('printer_id'), fn ($q) => $q->where('printer_id', $request->integer('printer_id')))
            ->when($request->filled('search'), function ($q) use ($request) {
                $term = '%'.$request->string('search').'%';
                $q->where(fn ($w) => $w->where('name', 'like', $term)->orWhere('subject', 'like', $term)->orWhere('sender', 'like', $term));
            })
            ->latest('received_at')->orderByDesc('id')
            ->paginate(min(100, $request->integer('per_page', 50)));

        return response()->json([
            'data' => ScanResource::collection($page->items())->resolve($request),
            'meta' => [
                'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total(),
                'new_count' => Scan::where('status', 'new')->count(),
                'email' => ['configured' => ScanImporter::mailboxConfigured(), 'address' => config('dash4.scans.address') ?: config('dash4.scans.username')],
                'folder' => ['configured' => ScanImporter::folderConfigured()],
            ],
        ]);
    }

    public function show(Request $request, Scan $scan): ScanResource
    {
        $this->ensureAllowed($request);

        return new ScanResource($scan->load(self::RELATIONS));
    }

    /** POST /api/v1/scans — envoi depuis le poste : `files[]` (20 au plus), `printer_id` facultatif. */
    public function store(Request $request): JsonResponse
    {
        $this->ensureAllowed($request);
        $data = $request->validate([
            'files' => ['required', 'array', 'min:1', 'max:20'],
            'files.*' => ['file', 'max:'.(Scan::MAX_BYTES / 1024), 'extensions:'.implode(',', Scan::EXTENSIONS)],
            'printer_id' => ['sometimes', 'nullable', 'integer', Rule::exists('printers', 'id')->whereNull('deleted_at')],
        ], ['files.required' => 'Choisissez au moins un fichier.'], ['files' => 'fichiers', 'files.*' => 'fichier']);

        $scans = [];
        foreach ($data['files'] as $file) {
            $content = (string) file_get_contents($file->getRealPath());
            $scan = ScanImporter::store($content, $file->getClientOriginalName() ?: 'scan.pdf', null, 'upload', [
                'printer_id' => $data['printer_id'] ?? null,
                'created_by' => $request->user()->id,
            ], includeTrashed: false)
                // Déjà reçu et encore là : on rend celui qui existe
                ?? Scan::query()->where('hash', hash('sha256', $content))->first();
            $scans[] = $scan->load(self::RELATIONS);
        }

        return response()->json(['data' => ScanResource::collection($scans)->resolve($request)], 201);
    }

    /** POST /api/v1/scans/fetch — relever les imprimantes tout de suite. */
    public function fetch(Request $request): JsonResponse
    {
        $this->ensureAllowed($request);
        $mailbox = app()->bound('dash4.scan_mailbox') ? app('dash4.scan_mailbox') : null;
        abort_unless($mailbox || ScanImporter::mailboxConfigured() || ScanImporter::folderConfigured(), 422,
            "La réception des scans n'est pas configurée sur le serveur (SCANS_HOST et SCANS_USERNAME, ou SCANS_DROP_PATH).");

        $result = ScanImporter::run($mailbox);
        abort_if($result['errors'] && ! $result['imported'], 502, $result['errors'][0]);

        return response()->json(['data' => $result, 'message' => "{$result['imported']} nouveau(x) scan(s)."]);
    }

    /** GET /api/v1/scans/{scan}/file — fichier (aperçu ou téléchargement). */
    public function file(Request $request, Scan $scan): StreamedResponse
    {
        $this->ensureAllowed($request);
        abort_unless(Storage::disk(Document::DISK)->exists($scan->path), 404, 'Fichier introuvable.');

        return Storage::disk(Document::DISK)->download($scan->path, $scan->name, [
            'Content-Type' => $scan->mime_type ?? 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** PATCH /api/v1/scans/{scan} — renommer (`name`) ou changer l'imprimante. */
    public function update(Request $request, Scan $scan): ScanResource
    {
        $this->ensureAllowed($request);
        abort_if($scan->status === 'attached', 422, 'Ce scan est déjà rattaché : renommez le document sur la fiche.');
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'printer_id' => ['sometimes', 'nullable', 'integer', Rule::exists('printers', 'id')->whereNull('deleted_at')],
        ], [], ['name' => 'nom']);
        if (isset($data['name'])) {
            $data['name'] = $this->withExtension(trim($data['name']), $scan->name);
        }
        $scan->update($data);

        return new ScanResource($scan->load(self::RELATIONS));
    }

    /**
     * POST /api/v1/scans/{scan}/attach — `type` (projects, journals, quotes…, voir Attachable), `id`,
     * `name` facultatif. Il faut pouvoir ajouter des documents à la fiche. Le scan devient un document de la fiche.
     */
    public function attach(Request $request, Scan $scan): JsonResponse
    {
        $this->ensureAllowed($request);
        abort_if($scan->status === 'attached', 422, 'Ce scan est déjà rattaché à une fiche.');
        $data = $request->validate([
            'type' => ['required', 'string', Rule::in(array_keys(Attachable::TYPES))],
            'id' => ['required', 'integer'],
            'name' => ['sometimes', 'nullable', 'string', 'max:255'],
        ], [], ['type' => 'type de fiche', 'id' => 'fiche', 'name' => 'nom']);

        $parent = Attachable::find($data['type'], (int) $data['id']);
        Attachable::authorizeAdd($request->user(), $parent);
        abort_unless(Storage::disk(Document::DISK)->exists($scan->path), 404, 'Fichier du scan introuvable.');

        $user = $request->user();
        $document = DB::transaction(function () use ($scan, $parent, $data, $user) {
            $path = "documents/{$data['type']}/{$parent->getKey()}/".basename($scan->path);
            Storage::disk(Document::DISK)->move($scan->path, $path);

            $document = $parent->documents()->make([
                'name' => filled($data['name'] ?? null) ? $this->withExtension(trim($data['name']), $scan->name) : $scan->name,
                'path' => $path,
                'mime_type' => $scan->mime_type,
                'size' => $scan->size,
            ]);
            $document->created_by = $user->id;
            $document->save();

            $scan->forceFill(['path' => $path, 'status' => 'attached', 'document_id' => $document->id, 'handled_by' => $user->id, 'handled_at' => now()])->save();

            return $document;
        });
        $parent->touch();

        return response()->json([
            'data' => [
                'scan' => (new ScanResource($scan->load(self::RELATIONS)))->resolve($request),
                'document' => (new DocumentResource($document->load('creator:id,firstname,lastname')))->resolve($request),
            ],
            'message' => 'Scan rattaché à « '.Attachable::label($parent).' ».',
        ], 201);
    }

    /** POST /api/v1/scans/{scan}/ignore — page blanche, doublon… ; `restore=1` pour le remettre à classer. */
    public function ignore(Request $request, Scan $scan): ScanResource
    {
        $this->ensureAllowed($request);
        abort_if($scan->status === 'attached', 422, 'Ce scan est déjà rattaché à une fiche.');
        $restore = $request->boolean('restore');
        $scan->forceFill(['status' => $restore ? 'new' : 'ignored', 'handled_by' => $restore ? null : $request->user()->id, 'handled_at' => $restore ? null : now()])->save();

        return new ScanResource($scan->load(self::RELATIONS));
    }

    /** DELETE /api/v1/scans/{scan} — scan pas encore rattaché : son auteur ou `printing.manage`. Le fichier est effacé. */
    public function destroy(Request $request, Scan $scan): JsonResponse
    {
        $this->ensureAllowed($request);
        abort_if($scan->status === 'attached', 422, 'Ce scan est rattaché à une fiche : supprimez le document depuis la fiche.');
        $user = $request->user();
        abort_unless($user->can('printing.manage') || (int) $scan->created_by === $user->id || $scan->status === 'ignored', 403,
            'Seul celui qui a envoyé ce scan peut le supprimer ; vous pouvez l\'ignorer.');
        $scan->delete();

        return response()->json(['message' => 'Scan supprimé.']);
    }

    private function withExtension(string $name, string $original): string
    {
        $ext = pathinfo($original, PATHINFO_EXTENSION);

        return $ext !== '' && strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== strtolower($ext) ? "{$name}.{$ext}" : $name;
    }

    private function ensureAllowed(Request $request): void
    {
        abort_unless($request->user()->can('printing.scan'), 403, "Vous n'avez pas accès aux scans.");
    }
}
