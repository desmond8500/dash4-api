<?php

namespace App\Http\Controllers\Api\V1\Portal;

use App\Enums\EquipmentStatus;
use App\Enums\TaskStatus;
use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Document;
use App\Models\Equipment;
use App\Models\Invoice;
use App\Models\PortalMessage;
use App\Models\Project;
use App\Models\Quote;
use App\Models\Task;
use App\Models\User;
use App\Notifications\ClientQuestionNotification;
use App\Support\PdfName;
use App\Support\Permissions;
use App\Support\Portal;
use App\Support\QuotePdf;
use Barryvdh\DomPDF\PDF as DomPdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * Espace client, en lecture (et questions sur les devis). Tout est cherché par App\Support\Portal, dans les dossiers
 * du client connecté : un identifiant d'un autre client répond 404. Les champs renvoyés sont listés ici un par un ;
 * ne jamais renvoyer une Resource de l'ERP (coûts, notes internes, noms des techniciens).
 */
class PortalController extends Controller
{
    /** GET /api/v1/portal/overview — projets, devis et factures du client. */
    public function overview(Request $request): JsonResponse
    {
        $client = $this->client($request);
        $unread = PortalMessage::query()->where('from_client', false)->whereNull('read_at')
            ->whereIn('quote_id', Portal::quotes($client)->select('id'))->selectRaw('quote_id, COUNT(*) as n')->groupBy('quote_id')->pluck('n', 'quote_id');

        return response()->json(['data' => [
            'projects' => Portal::projects($client)->with('installedSystems:id,project_id,progress')->latest('updated_at')->get()
                ->map(fn (Project $p) => $this->projectRow($p)),
            'quotes' => Portal::quotes($client)->with('project:id,name,client_id,client_visible,deleted_at')->orderByDesc('issued_at')->orderByDesc('id')->get()
                ->map(fn (Quote $q) => [...$this->quoteRow($q), 'unread' => (int) ($unread[$q->id] ?? 0)]),
            'invoices' => Portal::invoices($client)->orderByDesc('issued_at')->orderByDesc('id')->get()->map(fn (Invoice $i) => $this->invoiceRow($i)),
        ]]);
    }

    /** GET /api/v1/portal/projects/{id} */
    public function project(Request $request, int $id): JsonResponse
    {
        $client = $this->client($request);
        $project = Portal::projects($client)->with(['installedSystems' => fn ($q) => $q->with(['building:id,name', 'equipment.level.building', 'equipment.room.level.building', 'equipment.article:id,designation'])->orderBy('position')->orderBy('id')])->findOrFail($id);

        return response()->json(['data' => [
            ...$this->projectRow($project),
            'address' => $project->address,
            'systems' => $project->installedSystems->map(fn ($s) => [
                'id' => $s->id, 'name' => $s->name, 'building' => $s->building?->name, 'progress' => (int) $s->progress,
                'equipment' => $this->equipmentRows($s->equipment),
            ])->values(),
            // Interventions au planning : les dates seulement (le titre d'une tâche est interne)
            'interventions' => Task::query()->where('project_id', $project->id)->whereIn('status', TaskStatus::open())
                ->whereHas('assignees')->whereRaw('COALESCE(ends_at, starts_at) >= ?', [now()->startOfDay()->format('Y-m-d H:i:s')])
                ->orderBy('starts_at')->limit(20)->get(['id', 'starts_at', 'ends_at'])
                ->map(fn (Task $t) => ['from' => $t->starts_at?->toDateString(), 'to' => ($t->ends_at ?? $t->starts_at)?->toDateString()])
                ->unique()->take(5)->values(),
            'quotes' => Portal::quotes($client)->where('project_id', $project->id)->orderByDesc('issued_at')->get()->map(fn (Quote $q) => $this->quoteRow($q)),
            'invoices' => Portal::invoices($client)->where('project_id', $project->id)->orderByDesc('issued_at')->get()->map(fn (Invoice $i) => $this->invoiceRow($i)),
            'reports' => Portal::journals($client)->where('project_id', $project->id)->orderByDesc('date')->orderByDesc('id')->get()
                ->map(fn ($j) => ['id' => $j->id, 'title' => $j->title, 'type' => $j->type->label(), 'date' => $j->date?->toDateString()]),
            'reception_reports' => Portal::receptionReports($client)->where('project_id', $project->id)->orderByDesc('date')->get()
                ->map(fn ($r) => ['id' => $r->id, 'title' => $r->title, 'status' => $r->status->label(), 'date' => $r->date?->toDateString()]),
            'documents' => Portal::documents($client)->where('documentable_id', $project->id)->orderByDesc('id')->get()
                ->map(fn (Document $d) => ['id' => $d->id, 'name' => $d->name, 'size' => $d->size, 'date' => $d->created_at?->toDateString()]),
        ]]);
    }

    /** GET /api/v1/portal/quotes/{id} — les lignes du PDF (sections visibles, prix de vente), et les messages. */
    public function quote(Request $request, int $id): JsonResponse
    {
        $quote = $this->findQuote($request, $id)->load([
            'project:id,name,client_id,client_visible,deleted_at', 'sections' => fn ($q) => $q->where('is_visible', true), 'sections.lines',
            'groupedQuotes.sections' => fn ($q) => $q->where('is_visible', true), 'groupedQuotes.sections.lines',
        ]);
        PortalMessage::query()->where('quote_id', $quote->id)->where('from_client', false)->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['data' => [
            ...$this->quoteRow($quote),
            'subtotal' => $quote->subtotal,
            'discount_amount' => $quote->discount_amount,
            'tax' => ['label' => $quote->tax_mode->label(), 'amount' => $quote->tax_amount],
            'sections' => $this->sections($quote),
            // Devis groupé : le contenu de chaque devis regroupé, comme dans son PDF
            'grouped_quotes' => $quote->groupedQuotes->map(fn (Quote $q) => [
                'id' => $q->id, 'number' => $q->number, 'title' => $q->title, 'subtotal' => $q->subtotal, 'discount_amount' => $q->discount_amount,
                'sections' => $this->sections($q),
            ])->values(),
            'messages' => $this->thread($quote),
        ]]);
    }

    /** POST /api/v1/portal/quotes/{id}/messages — `body`. Prévient l'auteur du devis et le chef de projet. */
    public function ask(Request $request, int $id): JsonResponse
    {
        $quote = $this->findQuote($request, $id);
        $data = $request->validate(['body' => ['required', 'string', 'max:3000']], [], ['body' => 'message']);
        $account = $request->user();

        $message = new PortalMessage(['from_client' => true, 'client_account_id' => $account->id, 'author_name' => $account->name, 'body' => $data['body']]);
        $message->quote()->associate($quote)->save();

        $quote->loadMissing('project');
        $people = User::query()->where('is_active', true)->whereKey(array_filter([$quote->created_by, $quote->project?->manager_id]))->get()
            ->filter(fn (User $u) => $u->can('view', $quote));
        if ($people->isEmpty()) {
            $people = User::role(Permissions::ROLE_ADMIN)->where('is_active', true)->get();
        }
        rescue(fn () => Notification::send($people, new ClientQuestionNotification($message)));

        return response()->json(['data' => $this->thread($quote)], 201);
    }

    public function quotePdf(Request $request, int $id): Response
    {
        $quote = $this->findQuote($request, $id);

        return $this->file(QuotePdf::quote($quote, tracking: false), PdfName::quote($quote->loadMissing('client')));
    }

    public function invoicePdf(Request $request, int $id): Response
    {
        $invoice = Portal::invoices($this->client($request))->findOrFail($id);

        return $this->file(QuotePdf::invoice($invoice, tracking: false), PdfName::invoice($invoice));
    }

    public function reportPdf(Request $request, int $id): Response
    {
        $journal = Portal::journals($this->client($request))->findOrFail($id);

        return $this->file(QuotePdf::journal($journal), PdfName::journal($journal->loadMissing(['client', 'project.client'])));
    }

    public function receptionPdf(Request $request, int $id): Response
    {
        $report = Portal::receptionReports($this->client($request))->findOrFail($id);

        return $this->file(QuotePdf::receptionReport($report), PdfName::receptionReport($report->loadMissing('project.client')));
    }

    public function document(Request $request, int $id): Response
    {
        $document = Portal::documents($this->client($request))->findOrFail($id);
        abort_unless(Storage::disk(Document::DISK)->exists($document->path), 404, 'Fichier introuvable.');

        return Storage::disk(Document::DISK)->download($document->path, $document->name, [
            'Content-Type' => $document->mime_type ?? 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function client(Request $request): Client
    {
        return $request->user()->client;
    }

    /** Sections visibles d'un devis et leurs lignes, sans coût, coefficient ni commentaire. */
    private function sections(Quote $quote): Collection
    {
        return $quote->sections->map(fn ($s) => [
            'id' => $s->id,
            'title' => $s->title,
            'lines' => $s->lines->map(fn ($l) => [
                'id' => $l->id, 'designation' => $l->designation, 'reference' => $l->reference, 'unit' => $l->unit,
                'quantity' => (float) $l->quantity, 'unit_price' => $l->unit_price, 'line_total' => $l->line_total,
            ])->values(),
        ])->values()->toBase();
    }

    private function findQuote(Request $request, int $id): Quote
    {
        return Portal::quotes($this->client($request))->findOrFail($id);
    }

    private function file(DomPdf $pdf, string $name): Response
    {
        return $pdf->download($name);
    }

    private function thread(Quote $quote): Collection
    {
        return PortalMessage::query()->where('quote_id', $quote->id)->orderBy('id')->get()->map(fn (PortalMessage $m) => $m->present());
    }

    /**
     * Équipements d'un système, chaque équipement secondaire sous son équipement principal ; sans ceux déposés.
     * Rangés par bâtiment et niveau (sans niveau à la fin). De l'article, la désignation seulement, pour les totaux.
     * Jamais les caractéristiques (adresses IP, identifiants…), le numéro de série ni la description.
     */
    private function equipmentRows(Collection $equipment): Collection
    {
        $shown = $equipment->filter(fn (Equipment $e) => $e->status !== EquipmentStatus::Removed);
        $level = fn (Equipment $e) => $e->room?->level ?? $e->level;
        $row = fn (Equipment $e, bool $child) => [
            'id' => $e->id,
            'name' => $e->name,
            'model' => $e->model,
            'location' => collect([$level($e)?->name, $e->room?->name])->filter()->implode(' · ') ?: null,
            'level' => ($l = $level($e)) ? ['name' => $l->name, 'building' => $l->building?->name] : null,
            'room' => $e->room?->name,
            'article' => $e->article ? ['id' => $e->article->id, 'name' => $e->article->designation] : null,
            'quantity' => $e->quantity,
            'status' => ['value' => $e->status->value, 'label' => $e->status->label()],
            'secondary' => $child,
        ];

        return $shown->filter(fn (Equipment $e) => ! $e->parent_id || ! $shown->contains('id', $e->parent_id))
            ->sortBy(fn (Equipment $e) => ($l = $level($e)) ? [0, (int) $l->building?->position, (int) $l->building_id, (int) $l->position, $l->id] : [1, 0, 0, 0, 0])
            ->flatMap(fn (Equipment $e) => [$row($e, false), ...$shown->where('parent_id', $e->id)->map(fn (Equipment $c) => $row($c, true))->values()->all()])
            ->values()->toBase();
    }

    /** @return array<string, mixed> */
    private function projectRow(Project $p): array
    {
        return [
            'id' => $p->id,
            'name' => $p->name,
            'status' => ['value' => $p->status->value, 'label' => $p->status->label()],
            'start_date' => $p->start_date?->toDateString(),
            'end_date' => $p->end_date?->toDateString(),
            // Null : aucun système saisi, donc pas d'avancement à montrer
            'progress' => $p->installedSystems->isEmpty() ? null : (int) round($p->installedSystems->avg('progress')),
        ];
    }

    /** @return array<string, mixed> */
    private function quoteRow(Quote $q): array
    {
        return [
            'id' => $q->id,
            'number' => $q->number,
            'title' => $q->title,
            'status' => ['value' => $q->status->value, 'label' => $q->status->label()],
            'issued_at' => $q->issued_at?->toDateString(),
            'valid_until' => $q->valid_until?->toDateString(),
            'total' => $q->total,
            // Le nom figure déjà sur le PDF du devis ; `visible` : la page du projet s'ouvre
            'project' => $q->relationLoaded('project') && $q->project ? [
                'id' => $q->project->id, 'name' => $q->project->name, 'visible' => $q->project->client_visible && ! $q->project->trashed() && $q->project->client_id === $q->client_id,
            ] : null,
        ];
    }

    /** @return array<string, mixed> */
    private function invoiceRow(Invoice $i): array
    {
        return [
            'id' => $i->id,
            'number' => $i->number,
            'title' => $i->title,
            'status' => ['value' => $i->status->value, 'label' => $i->status->label()],
            'issued_at' => $i->issued_at?->toDateString(),
            'due_at' => $i->due_at?->toDateString(),
            'total' => $i->total,
            'remaining_amount' => $i->remainingAmount(),
        ];
    }
}
