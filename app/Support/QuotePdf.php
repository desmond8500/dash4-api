<?php

namespace App\Support;

use App\Enums\QuoteLineCategory;
use App\Models\Company;
use App\Models\DeliveryNote;
use App\Models\Document;
use App\Models\Intern;
use App\Models\Invoice;
use App\Models\Badge;
use App\Models\BadgeTemplate;
use App\Models\Contract;
use App\Models\Journal;
use App\Models\Plan;
use App\Models\Project;
use App\Models\ReceptionReport;
use App\Models\Room;
use App\Models\Sheet;
use App\Models\Purchase;
use App\Models\Quote;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as DomPdf;
use Illuminate\Support\Facades\Storage;

/** PDF du devis, de sa proposition technique et de ses bordereaux. */
final class QuotePdf
{
    /**
     * @param  bool|null  $neutral  version neutre (sans les informations de l'entreprise) ; null : réglage du devis
     * @param  bool  $tracking  page de suivi « Déposé / Payé » en fin de document (pas dans les envois au client)
     * @param  bool  $proposal  proposition technique à la suite du devis, dans le même PDF
     * @param  bool  $withoutTotal  sans le tableau des totaux (total HT, taxe, total général) ; les lignes gardent leurs prix
     */
    public static function quote(Quote $quote, ?bool $neutral = null, bool $tracking = true, bool $proposal = false, bool $withoutTotal = false): DomPdf
    {
        $quote->load([
            'client.phones', 'client.emails', 'project', 'bankAccount',
            'sections' => fn ($q) => $q->where('is_visible', true), 'sections.lines',
            'deposits' => fn ($q) => $q->where('show_on_pdf', true),
            'documents' => fn ($q) => $q->reorder()->orderBy('created_at')->orderBy('id'),
            'groupedQuotes.project:id,name', 'groupedQuotes.client.phones', 'groupedQuotes.client.emails',
            'groupedQuotes.sections' => fn ($q) => $q->where('is_visible', true), 'groupedQuotes.sections.lines',
        ]);
        $company = self::issuer($quote->project);
        $neutral ??= (bool) $quote->is_neutral;
        $signatureOn = ! $neutral && $quote->show_signature && ($company->signatureSettings()['quote'] ?? true);

        return self::paged(Pdf::loadView('pdf.quote', [
            ...self::common($company),
            'quote' => $quote,
            'neutral' => $neutral,
            // La page de suivi récapitule les totaux : absente d'un PDF sans total
            'tracking' => $tracking && ! $neutral && ! $withoutTotal ? self::quoteTracking($quote) : null,
            'withoutTotal' => $withoutTotal,
            // Instance à part : la proposition ne garde que les centrales et organes des sections
            'proposal' => $proposal ? self::proposalData(Quote::query()->findOrFail($quote->id)) : null,
            'signature' => $signatureOn ? self::dataUri('local', $company->signature_path) : null,
            'stamp' => $signatureOn ? self::dataUri('local', $company->stamp_path) : null,
        ])->setPaper('a4'));
    }

    /**
     * Proposition technique, comme les « Détails techniques » de Dash3 : une page par section imprimée,
     * son texte, puis ses équipements (centrales et organes seulement, par catégorie) avec la photo,
     * la référence, la description et la fiche technique de l'article, le commentaire de la ligne et la quantité.
     */
    public static function proposal(Quote $quote): DomPdf
    {
        return self::paged(Pdf::loadView('pdf.proposal', [
            ...self::common(self::issuer($quote->project)),
            ...self::proposalData($quote),
        ])->setPaper('a4'));
    }

    /**
     * Données de la proposition technique (pdf.partials.proposal_body) : le devis, **toutes** ses sections imprimées
     * (une section sans équipement garde son titre et son texte, avec une mention), leurs équipements (centrales,
     * organes, lignes « Autre »), les photos des articles et les options d'affichage.
     *
     * @return array{quote: Quote, sections: \Illuminate\Support\Collection, photos: array<int, string>, options: array}
     */
    public static function proposalData(Quote $quote): array
    {
        $quote->load([
            'client', 'project',
            'sections' => fn ($q) => $q->where('is_visible', true)->orderBy('position')->orderBy('id'),
            'sections.lines.article.links',
        ]);

        $sections = $quote->sections
            ->each(fn ($s) => $s->setRelation('lines', self::proposalLines($s->lines)))
            ->values();

        // Photos des articles intégrées au PDF : 3 Mo chacune et 60 au plus
        $photos = $sections->flatMap(fn ($s) => $s->lines->pluck('article'))->filter(fn ($a) => $a?->image_path)
            ->unique('id')->take(60)
            ->mapWithKeys(function ($article) {
                $disk = Storage::disk('public');
                $ok = $disk->exists($article->image_path) && $disk->size($article->image_path) <= 3 * 1024 * 1024;

                return [$article->id => $ok ? self::dataUri('public', $article->image_path) : null];
            })->filter()->all();

        return [
            'quote' => $quote,
            'sections' => $sections,
            'photos' => $photos,
            'options' => $quote->proposalOptions(),
        ];
    }

    /**
     * Lignes reprises dans la proposition technique : centrales, organes et lignes « Autre » (non classées, souvent
     * des équipements saisis à la main), triées par catégorie en gardant l'ordre du devis dans chaque catégorie.
     * Câbles, accessoires et main-d'œuvre n'y sont pas (règle de Dash3).
     *
     * @param  \Illuminate\Support\Collection<int, \App\Models\QuoteLine>  $lines
     * @return \Illuminate\Support\Collection<int, \App\Models\QuoteLine>
     */
    public static function proposalLines($lines)
    {
        $order = [QuoteLineCategory::Central->value => 0, QuoteLineCategory::Device->value => 1, QuoteLineCategory::Other->value => 2];

        return $lines->values()
            ->filter(fn ($l) => isset($order[$l->category->value]))
            ->map(fn ($l, $i) => [$l, $i])
            ->sortBy(fn ($pair) => [$order[$pair[0]->category->value], $pair[1]])
            ->map(fn ($pair) => $pair[0])
            ->values();
    }

    /** Quantitatif (sans prix ni forfaits) de tout le devis ou d'une section. */
    public static function quantities(QuoteQuantities $quantities, ?bool $neutral = null): DomPdf
    {
        $quote = $quantities->quote->loadMissing(['client', 'project']);
        $company = self::issuer($quote->project);

        return self::paged(Pdf::loadView('pdf.quote_quantities', [
            ...self::common($company),
            'quote' => $quote,
            'quantities' => $quantities,
            'neutral' => $neutral ?? (bool) $quote->is_neutral,
        ])->setPaper('a4'));
    }

    public static function deliveryNote(DeliveryNote $note): DomPdf
    {
        $note->load(['quote.client.phones', 'quote.project', 'lines']);
        $company = self::issuer($note->quote?->project);
        $signatureOn = $company->signatureSettings()['delivery_note'] ?? true;

        return self::paged(Pdf::loadView('pdf.delivery_note', [
            ...self::common($company),
            'note' => $note,
            'quote' => $note->quote,
            'signature' => $signatureOn ? self::dataUri('local', $company->signature_path) : null,
            'stamp' => $signatureOn ? self::dataUri('local', $company->stamp_path) : null,
        ])->setPaper('a4'));
    }

    /**
     * @param  bool  $tracking  page de suivi « Déposé / Payé » en fin de document (pas dans les envois au client)
     * @param  bool  $withoutTotal  sans le tableau des totaux (total HT, taxe, total général, reste à payer)
     * @param  bool  $proposal  proposition technique du devis facturé à la suite (celle de chaque devis d'un devis groupé)
     */
    public static function invoice(Invoice $invoice, bool $tracking = true, bool $withoutTotal = false, bool $proposal = false): DomPdf
    {
        $invoice->load(['client.phones', 'client.emails', 'project', 'quote.project', 'bankAccount', 'lines', 'payments', 'creditNotes']);
        $company = self::issuer($invoice->project ?? $invoice->quote?->project);
        $signatureOn = $invoice->show_signature && ($company->signatureSettings()['invoice'] ?? true);

        return self::paged(Pdf::loadView('pdf.invoice', [
            ...self::common($company),
            ...self::invoiceGrouped($invoice),
            'invoice' => $invoice,
            'tracking' => $tracking && ! $withoutTotal && $invoice->status->value !== 'cancelled' ? self::invoiceTracking($invoice) : null,
            'withoutTotal' => $withoutTotal,
            'proposals' => $proposal ? self::invoiceProposals($invoice) : [],
            'signature' => $signatureOn ? self::dataUri('local', $company->signature_path) : null,
            'stamp' => $signatureOn ? self::dataUri('local', $company->stamp_path) : null,
        ])->setPaper('a4'));
    }

    /**
     * Propositions techniques jointes à une facture : celle du devis facturé, ou celle de chaque devis
     * d'un devis groupé ; seules celles qui ont un contenu (texte ou équipements) sont gardées.
     *
     * @return list<array{quote: Quote, sections: \Illuminate\Support\Collection, photos: array<int, string>, options: array}>
     */
    public static function invoiceProposals(Invoice $invoice): array
    {
        $sources = $invoice->lines()->whereNotNull('source_quote_id')->pluck('source_quote_id')->unique()->values();
        $quote = $invoice->quote_id ? Quote::query()->find($invoice->quote_id) : null;
        if (! $quote && $sources->isEmpty()) {
            return [];
        }
        $quotes = $sources->isNotEmpty() ? $sources->map(fn ($id) => Quote::query()->find($id))->filter()->values()
            : ($quote->isGrouped() ? $quote->groupedQuotes()->get()->map(fn (Quote $q) => Quote::query()->findOrFail($q->id)) : collect([$quote]));

        return $quotes->map(fn (Quote $q) => self::proposalData($q))
            ->filter(fn (array $p) => $p['sections']->isNotEmpty())
            ->values()->all();
    }

    /**
     * Facture d'un devis groupé, présentée comme le devis groupé : en première page la liste des devis
     * (chaque ligne « Devis N° — objet » de la facture retrouve son devis), puis chaque devis regroupé sur
     * ses pages, comme un devis ordinaire. Facture d'un autre devis : rien de plus.
     *
     * @return array{groupedQuotes: \Illuminate\Support\Collection<int, Quote>, groupedRows: list<array{quote: Quote, line: \App\Models\InvoiceLine}>, otherLines: \Illuminate\Support\Collection<int, \App\Models\InvoiceLine>}
     */
    public static function invoiceGrouped(Invoice $invoice): array
    {
        $sources = $invoice->lines->pluck('source_quote_id')->filter()->unique()->values();
        if ($sources->isNotEmpty()) {
            return self::invoiceOfQuotes($invoice, $sources->all());
        }
        $quote = $invoice->quote;
        if (! $quote || ! $quote->isGrouped()) {
            return ['groupedQuotes' => collect(), 'groupedRows' => [], 'otherLines' => $invoice->lines];
        }
        $quote->load([
            'groupedQuotes.project:id,name', 'groupedQuotes.client.phones', 'groupedQuotes.client.emails',
            'groupedQuotes.sections' => fn ($q) => $q->where('is_visible', true), 'groupedQuotes.sections.lines',
        ]);
        $grouped = $quote->groupedQuotes;

        $rows = [];
        $others = collect();
        foreach ($invoice->lines as $line) {
            $match = $grouped->first(fn (Quote $q) => str_starts_with((string) $line->designation, "Devis {$q->number} — ") || $line->designation === "Devis {$q->number}");
            if ($match) {
                $rows[] = ['quote' => $match, 'line' => $line];
            } else {
                $others->push($line);
            }
        }

        return ['groupedQuotes' => $grouped, 'groupedRows' => $rows, 'otherLines' => $others];
    }

    /**
     * Relevé de factures : la liste avec le reste à payer, puis (`$details`) chaque facture sur ses pages.
     * Au nom de l'entreprise, ou du client du projet parent si toutes les factures sont de ce projet.
     */
    public static function statement(\App\Models\InvoiceStatement $statement, bool $details = true): DomPdf
    {
        $statement->load(['client', 'invoices' => fn ($q) => $q->with(['client.phones', 'client.emails', 'project', 'quote.project', 'bankAccount', 'lines', 'payments', 'depositPayments', 'creditNotes'])]);
        $projects = $statement->invoices->map(fn (Invoice $i) => $i->project ?? $i->quote?->project);
        $company = self::issuer($projects->map(fn ($p) => $p?->id)->unique()->count() === 1 ? $projects->first() : null);
        $signatureOn = $company->signatureSettings()['invoice'] ?? true;
        $signature = $signatureOn ? self::dataUri('local', $company->signature_path) : null;
        $stamp = $signatureOn ? self::dataUri('local', $company->stamp_path) : null;

        return self::paged(Pdf::loadView('pdf.invoice_statement', [
            ...self::common($company),
            'statement' => $statement,
            'totals' => $statement->totals(),
            'bank' => $statement->invoices->pluck('bankAccount')->filter()->first(),
            'signature' => $signature,
            'stamp' => $stamp,
            'details' => $details ? $statement->countedInvoices()->map(fn (Invoice $i) => [
                ...self::invoiceGrouped($i),
                'invoice' => $i,
                'signature' => $i->show_signature ? $signature : null,
                'stamp' => $i->show_signature ? $stamp : null,
            ])->all() : [],
        ])->setPaper('a4'));
    }

    /**
     * Facture groupée (plusieurs devis) : même présentation, une ligne par devis puis chaque devis sur ses pages.
     * `note` : la ligne ne facture qu'une partie du devis (solde).
     *
     * @param  list<int>  $ids
     */
    private static function invoiceOfQuotes(Invoice $invoice, array $ids): array
    {
        $quotes = Quote::withTrashed()->whereKey($ids)->with([
            'project:id,name', 'client.phones', 'client.emails',
            'sections' => fn ($q) => $q->where('is_visible', true), 'sections.lines',
        ])->get()->keyBy('id');
        [$rows, $others] = $invoice->lines->partition(fn ($l) => $l->source_quote_id && $quotes->has($l->source_quote_id));

        return [
            'groupedQuotes' => collect($ids)->map(fn ($id) => $quotes->get($id))->filter()->values(),
            'groupedRows' => $rows->map(function ($l) use ($quotes) {
                $quote = $quotes[$l->source_quote_id];

                return ['quote' => $quote, 'line' => $l, 'note' => $l->line_total === $quote->netAmount() ? null
                    : 'Partie facturée ici, sur un devis de '.number_format($quote->netAmount(), 0, ',', ' ').' HT'];
            })->values()->all(),
            'otherLines' => $others->values(),
        ];
    }

    public static function creditNote(\App\Models\CreditNote $note): DomPdf
    {
        $note->load(['invoice.bankAccount', 'invoice.project', 'client.phones', 'client.emails']);
        $company = self::issuer($note->invoice?->project);
        $signatureOn = $company->signatureSettings()['invoice'] ?? true;

        return self::paged(Pdf::loadView('pdf.credit_note', [
            ...self::common($company),
            'note' => $note,
            'signature' => $signatureOn ? self::dataUri('local', $company->signature_path) : null,
            'stamp' => $signatureOn ? self::dataUri('local', $company->stamp_path) : null,
        ])->setPaper('a4'));
    }

    /** @param  array<string, mixed>  $data */
    public static function projectSummary(array $data): DomPdf
    {
        $project = $data['project'] ?? null;

        return self::paged(Pdf::loadView('pdf.project_summary', [...self::common(self::issuer($project instanceof Project ? $project : null)), ...$data])->setPaper('a4'));
    }

    public static function purchaseOrder(Purchase $purchase): DomPdf
    {
        $purchase->load(['provider', 'project', 'lines']);
        $company = Company::current();
        $signatureOn = $company->signatureSettings()['purchase_order'] ?? true;

        return self::paged(Pdf::loadView('pdf.purchase_order', [
            ...self::common($company),
            'purchase' => $purchase,
            'signature' => $signatureOn ? self::dataUri('local', $company->signature_path) : null,
            'stamp' => $signatureOn ? self::dataUri('local', $company->stamp_path) : null,
        ])->setPaper('a4'));
    }

    /** Demande de prix au fournisseur : lignes sans prix (colonnes prix et délai à remplir). */
    public static function priceRequest(Purchase $purchase): DomPdf
    {
        $purchase->load(['provider', 'project', 'lines']);
        $company = Company::current();
        $signatureOn = $company->signatureSettings()['purchase_order'] ?? true;

        return self::paged(Pdf::loadView('pdf.price_request', [
            ...self::common($company),
            'purchase' => $purchase,
            'signature' => $signatureOn ? self::dataUri('local', $company->signature_path) : null,
            'stamp' => $signatureOn ? self::dataUri('local', $company->stamp_path) : null,
        ])->setPaper('a4'));
    }

    /** Rapport d'intervention : sections, intervenants et photos (12 au plus). */
    public static function journal(Journal $journal): DomPdf
    {
        $journal->load(['project', 'client', 'task', 'sections.documents', 'participants.user', 'participants.contact', 'creator', 'documents']);
        // Au plus 30 photos en tout : d'abord celles des sections, puis les photos générales
        $budget = 30;
        $images = function ($documents, int $max) use (&$budget) {
            $list = $documents
                ->filter(fn ($d) => in_array($d->mime_type, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true))
                ->take(min($max, max(0, $budget)))
                ->map(fn ($d) => ['name' => $d->name, 'src' => self::dataUri(Document::DISK, $d->path)])
                ->filter(fn ($p) => $p['src'] !== null)
                ->values();
            $budget -= $list->count();

            return $list;
        };
        $sectionPhotos = $journal->sections->mapWithKeys(fn ($s) => [$s->id => $images($s->documents, 9)]);
        $photos = $images($journal->documents, 12);

        return self::paged(Pdf::loadView('pdf.journal', [
            ...self::common(self::issuer($journal->project)),
            'journal' => $journal,
            'photos' => $photos,
            'sectionPhotos' => $sectionPhotos,
        ])->setPaper('a4'));
    }

    /** Procès-verbal de réception : parties et logos, systèmes réceptionnés, réserves, signatures. */
    public static function receptionReport(ReceptionReport $report): DomPdf
    {
        $report->load(['project.client', 'quote', 'systems.equipment', 'systems.building']);
        $company = self::issuer($report->project);
        $signatureOn = $company->signatureSettings()['acceptance'] ?? true;
        $logos = collect(ReceptionReport::PARTIES)->mapWithKeys(fn ($label, $key) => [$key => self::dataUri('public', $report->{"{$key}_logo_path"})]);

        return self::paged(Pdf::loadView('pdf.reception_report', [
            ...self::common($company),
            'report' => $report,
            'logos' => $logos,
            'signature' => $signatureOn ? self::dataUri('local', $company->signature_path) : null,
            'stamp' => $signatureOn ? self::dataUri('local', $company->stamp_path) : null,
        ])->setPaper('a4'));
    }

    /** Fiche technique : en-tête, contact et tableau des zones. */
    public static function sheet(Sheet $sheet): DomPdf
    {
        $sheet->load(['project.client', 'building', 'installedSystem', 'zones']);
        $rooms = Room::query()->whereIn('id', $sheet->zones->pluck('room_id')->filter())->with('level')->get()->keyBy('id');

        return self::paged(Pdf::loadView('pdf.sheet', [...self::common(self::issuer($sheet->project)), 'sheet' => $sheet, 'rooms' => $rooms])->setPaper('a4'));
    }

    /**
     * Dossier des ouvrages exécutés (DOE) : bâtiments, systèmes et équipements (caractéristiques,
     * emplacement, n° de série), plans (images jointes, PDF listés), fiches, PV et documents.
     */
    public static function doe(Project $project): DomPdf
    {
        $project->load([
            'client', 'manager', 'buildings.levels.rooms',
            'installedSystems.building', 'installedSystems.equipment.article', 'installedSystems.documents',
            'installedSystems.equipment.documents', 'plans.building', 'plans.level', 'plans.markers',
            'sheets.zones', 'receptionReports',
        ]);
        $places = [];
        foreach ($project->buildings as $b) {
            foreach ($b->levels as $l) {
                $places["l{$l->id}"] = "{$b->name} › {$l->name}";
                foreach ($l->rooms as $r) {
                    $places["r{$r->id}"] = "{$b->name} › {$l->name} › {$r->name}";
                }
            }
        }
        // Plans joints au dossier : aperçus de l'éditeur (repères et légende), sinon l'image d'origine
        $planImages = $project->plans->take(20)->mapWithKeys(fn ($p) => [$p->id => self::planPages($p)])->filter();

        return self::paged(Pdf::loadView('pdf.doe', [
            ...self::common(self::issuer($project)),
            'project' => $project,
            'places' => $places,
            'planImages' => $planImages,
        ])->setPaper('a4'));
    }

    /** Schéma d'une baie (face avant, et arrière si équipée), A4 portrait. Aucun prix. */
    public static function rack(\App\Models\Rack $rack): DomPdf
    {
        $rack->load(['items.equipment.installedSystem:id,name', 'level.building', 'room', 'project.client']);
        $faces = ['front' => $rack->items->where('face', 'front')->values()];
        if ($rack->items->contains('face', 'rear')) {
            $faces['rear'] = $rack->items->where('face', 'rear')->values();
        }

        return self::paged(Pdf::loadView('pdf.rack', [
            ...self::common(self::issuer($rack->project)),
            'rack' => $rack,
            'project' => $rack->project,
            'faces' => $faces,
            'place' => collect([$rack->level?->building?->name, $rack->level?->name, $rack->room?->name])->filter()->join(' › '),
        ])->setPaper('a4'));
    }

    /**
     * Quantitatif de chantier en PDF : `merged` (fusionné), `levels` (détaillé par niveau) ou `both`.
     * Aucun prix. Au nom du client du projet parent pour un sous-projet réglé ainsi.
     */
    public static function siteQuantity(\App\Models\Quantity $quantity, string $mode = 'both'): DomPdf
    {
        $quantity->load(['rows.article:id,designation,reference,unit', 'project.client', 'building:id,name', 'installedSystem:id,name']);

        return self::paged(Pdf::loadView('pdf.site_quantity', [
            ...self::common(self::issuer($quantity->project)),
            'quantity' => $quantity,
            'mode' => $mode,
            ...QuantityReport::data($quantity, $mode),
        ])->setPaper('a4'));
    }

    /**
     * Systèmes du chantier en PDF : `merged` (fusionné), `levels` (détaillé par niveau) ou `both` ;
     * un système ou tous. Aucun prix. Au nom du client du projet parent pour un sous-projet réglé ainsi.
     */
    public static function siteSystems(Project $project, ?int $systemId, string $mode = 'both'): DomPdf
    {
        $project->loadMissing('client');

        return self::paged(Pdf::loadView('pdf.site_systems', [
            ...self::common(self::issuer($project)),
            'project' => $project,
            'mode' => $mode,
            ...SystemsReport::data($project, $systemId, $mode),
        ])->setPaper('a4'));
    }

    /** Synoptique des bâtiments (niveaux, pièces, et au choix les équipements), en A4 paysage. Aucun prix. */
    /** `$anonymous` : sans aucune information de l'entreprise (logo, nom, coordonnées, mentions) ; le chantier et le client restent. */
    public static function synoptic(Project $project, ?int $buildingId, bool $withEquipment, bool $anonymous = false): DomPdf
    {
        $project->loadMissing('client');

        return self::paged(Pdf::loadView('pdf.synoptic', [
            ...self::common(self::issuer($project)),
            ...($anonymous ? ['logo' => null] : []),
            'project' => $project,
            'anonymous' => $anonymous,
            ...BuildingSynoptic::data($project, $buildingId, $withEquipment),
        ])->setPaper('a4', 'landscape'));
    }

    /**
     * Badges au format carte CR80 (85,6 × 54 mm) : `cards` une carte par page (imprimante à cartes),
     * `sheet` planche A4 de 10 cartes à découper.
     *
     * @param  \Illuminate\Support\Collection<int, Badge>  $badges
     */
    /** Rapport de stage : la fiche, les projets, puis les activités (notées, tâches, journaux) sur la période. */
    public static function internReport(Intern $intern): DomPdf
    {
        $company = Company::current();
        $signatureOn = $company->signatureSettings()['internship'] ?? true;

        return self::paged(Pdf::loadView('pdf.intern_report', [
            ...self::common($company),
            'intern' => $intern,
            'activities' => InternActivities::for($intern),
            'signature' => $signatureOn ? self::dataUri('local', $company->signature_path) : null,
            'stamp' => $signatureOn ? self::dataUri('local', $company->stamp_path) : null,
        ])->setPaper('a4'));
    }

    /** Attestation de stage : nom, dates et durée, signature et cachet de l'entreprise. */
    public static function internCertificate(Intern $intern): DomPdf
    {
        $company = Company::current();
        $signatureOn = $company->signatureSettings()['internship'] ?? true;

        return self::paged(Pdf::loadView('pdf.intern_certificate', [
            ...self::common($company),
            'intern' => $intern,
            'signature' => $signatureOn ? self::dataUri('local', $company->signature_path) : null,
            'stamp' => $signatureOn ? self::dataUri('local', $company->stamp_path) : null,
        ])->setPaper('a4'));
    }

    /** Fiche d'évaluation du stage, modèle de l'ESP : questions générales et appréciations, puis la grille. */
    public static function internEvaluation(Intern $intern): DomPdf
    {
        $company = Company::current();
        $signatureOn = $company->signatureSettings()['internship'] ?? true;
        $logo = resource_path('images/esp_logo.png');

        return Pdf::loadView('pdf.intern_evaluation', [
            ...self::common($company),
            'intern' => $intern,
            'evaluation' => InternEvaluation::normalize($intern->evaluation) ?? InternEvaluation::normalize([]),
            'grid' => InternEvaluation::GRID,
            'schoolLogo' => is_file($logo) ? 'data:image/png;base64,'.base64_encode((string) file_get_contents($logo)) : null,
            'signature' => $signatureOn ? self::dataUri('local', $company->signature_path) : null,
            'stamp' => $signatureOn ? self::dataUri('local', $company->stamp_path) : null,
        ])->setPaper('a4');
    }

    /**
     * Badges en PDF, d'après la mise en page libre de leur modèle (BadgeLayout) :
     * `card` = une carte CR80 par page, recto puis verso (imprimante à cartes) ;
     * `a4` = planches de 10 cartes en paysage (9 en portrait) avec traits de coupe, chaque planche de rectos
     * suivie de celle des versos en miroir, pour une impression recto verso bord long ;
     * `handover` = liste de remise (nom, numéro, modèle, case de signature).
     *
     * @param  \Illuminate\Support\Collection<int, Badge>  $badges
     */
    public static function badges($badges, string $format = 'card'): DomPdf
    {
        $company = Company::current();
        if ($format === 'handover') {
            // Liste de remise d'un seul sous-projet : à son nom s'il est réglé ainsi
            $projects = $badges->pluck('project_id')->unique();
            $project = $projects->count() === 1 && $projects->first() ? Project::find($projects->first()) : null;

            return self::paged(Pdf::loadView('pdf.badge_handover', [
                ...self::common(self::issuer($project)),
                'badges' => $badges,
                'statuses' => Badge::STATUSES,
            ])->setPaper('a4'));
        }

        $images = [];
        $image = function (?string $path) use (&$images) {
            if (! $path) {
                return null;
            }

            return $images[$path] ??= self::dataUri('public', $path);
        };
        $companyLogo = $company->logo_path;
        $cards = $badges->map(function (Badge $b) use ($image, $companyLogo) {
            $t = $b->template ?? new BadgeTemplate;
            [$w, $h] = BadgeLayout::size($t->orientation ?? 'landscape');
            $resolve = fn (array $elements) => array_map(function (array $e) use ($b, $t, $image, $companyLogo) {
                $e['value'] = match ($e['type']) {
                    'text' => (string) ($e['text'] ?? ''),
                    'field' => BadgeLayout::value((string) ($e['field'] ?? ''), $b, $b->holder),
                    default => '',
                };
                $e['src'] = match ($e['type']) {
                    'photo' => $image($b->holder?->photo_path),
                    'logo' => $image($t->logo_path ?: $companyLogo),
                    default => null,
                };

                return $e;
            }, $elements);

            return [
                'w' => $w, 'h' => $h,
                'front' => $resolve(BadgeLayout::front($t)),
                'front_bg' => $image($t->background_path),
                'back' => $t->has_back ? $resolve(BadgeLayout::back($t)) : null,
                'back_bg' => $t->has_back ? $image($t->back_background_path) : null,
            ];
        })->values();

        if ($format === 'a4') {
            $pages = [];
            foreach ($cards->groupBy(fn ($c) => $c['w'] > $c['h'] ? 'l' : 'p') as $group) {
                $first = $group->first();
                $portrait = $first['w'] < $first['h'];
                [$cols, $rows] = $portrait ? [3, 3] : [2, 5];
                foreach ($group->chunk($cols * $rows) as $chunk) {
                    $sheet = ['cols' => $cols, 'rows' => $rows, 'w' => $first['w'], 'h' => $first['h'],
                        'x0' => round((210 - $cols * $first['w']) / 2, 2), 'y0' => round((297 - $rows * $first['h']) / 2, 2)];
                    $slots = $chunk->values()->map(fn ($c, $i) => ['card' => $c, 'col' => $i % $cols, 'row' => intdiv($i, $cols)]);
                    $pages[] = [...$sheet, 'side' => 'front', 'slots' => $slots];
                    if ($slots->contains(fn ($s) => $s['card']['back'] !== null)) {
                        // Verso en miroir : la carte de la colonne 1 se retrouve en dernière colonne
                        $pages[] = [...$sheet, 'side' => 'back', 'slots' => $slots->map(fn ($s) => [...$s, 'col' => $cols - 1 - $s['col']])];
                    }
                }
            }

            return Pdf::loadView('pdf.badge_sheets', ['pages' => $pages])->setPaper('a4');
        }

        $first = $cards->first() ?? ['w' => BadgeLayout::CARD_LONG, 'h' => BadgeLayout::CARD_SHORT];
        $mm = 72 / 25.4;

        return Pdf::loadView('pdf.badge_cards', ['cards' => $cards, 'w' => $first['w'], 'h' => $first['h']])
            ->setPaper([0, 0, round($first['w'] * $mm, 2), round($first['h'] * $mm, 2)]);
    }

    /** Contrat de maintenance : parties, durée, facturation, prestations et conditions. */
    public static function contract(Contract $contract): DomPdf
    {
        $contract->load(['client', 'project', 'lines']);
        $company = self::issuer($contract->project);

        $signatureOn = $company->signatureSettings()['contract'] ?? true;

        return self::paged(Pdf::loadView('pdf.contract', [
            ...self::common($company),
            'contract' => $contract,
            'signature' => $signatureOn ? self::dataUri('local', $company->signature_path) : null,
            'stamp' => $signatureOn ? self::dataUri('local', $company->stamp_path) : null,
        ])->setPaper('a4'));
    }

    /** CV de l'espace personnel : une ou deux colonnes, couleur et police choisies. */
    public static function cv(\App\Models\Cv $cv): DomPdf
    {
        $cv->load('sections.items');
        $fonts = ['sans' => 'DejaVu Sans', 'serif' => 'DejaVu Serif', 'mono' => 'DejaVu Sans Mono'];
        $side = ['skills', 'languages', 'certifications'];
        $sections = $cv->sections->filter(fn ($s) => $s->items->isNotEmpty());

        return Pdf::loadView('pdf.cv', [
            'cv' => $cv,
            'font' => $fonts[$cv->font] ?? 'DejaVu Sans',
            'photo' => $cv->show_photo ? self::dataUri('public', $cv->photo_path) : null,
            'two' => $cv->layout === 'two_columns',
            'main' => $cv->layout === 'two_columns' ? $sections->reject(fn ($s) => in_array($s->type, $side, true))->values() : $sections->values(),
            'aside' => $cv->layout === 'two_columns' ? $sections->filter(fn ($s) => in_array($s->type, $side, true))->values() : collect(),
        ])->setPaper('a4');
    }

    /**
     * Suivi d'un devis : le devis (déposé = envoyé), puis chaque acompte (déposé = sa facture envoyée,
     * payé = acompte reçu) et le solde ; sans acompte, le devis est payé quand ses factures le sont.
     */
    public static function quoteTracking(Quote $quote): array
    {
        $deposits = $quote->deposits()->with(['invoices' => fn ($q) => $q->with('emails')])->orderBy('due_date')->orderBy('id')->get();
        $invoices = $quote->invoices()->whereIn('status', \App\Enums\InvoiceStatus::counted())->get();
        // Part du devis dans les factures groupées réglées, taxe comprise
        $groupPaid = $quote->countedGroupLines()->filter(fn ($l) => $l->invoice->status === \App\Enums\InvoiceStatus::Paid);
        $groupPaidTotal = TaxCalculator::totals((int) $groupPaid->sum('line_total'), $quote->tax_mode, $quote->vat_rate, $quote->brs_rate)['total'];
        $paidByInvoices = $quote->total > 0 && $invoices->filter(fn ($i) => $i->status === \App\Enums\InvoiceStatus::Paid)->sum('total') + $groupPaidTotal >= $quote->total;

        $rows = [[
            'label' => 'Devis '.$quote->number,
            'amount' => $quote->total,
            'deposited_at' => $quote->sent_at,
            'payable' => $deposits->isEmpty(),
            'paid' => $paidByInvoices,
            'paid_at' => $paidByInvoices ? $invoices->concat($groupPaid->map(fn ($l) => $l->invoice))->max('paid_at') : null,
        ]];
        foreach ($deposits as $deposit) {
            $rows[] = [
                'label' => 'Acompte — '.$deposit->label,
                'amount' => $deposit->amount,
                'deposited_at' => $deposit->invoices->flatMap->emails->max('sent_at'),
                'payable' => true,
                'paid' => (bool) $deposit->is_paid,
                'paid_at' => $deposit->paid_at,
            ];
        }
        if ($deposits->isNotEmpty()) {
            $rows[] = [
                'label' => 'Solde',
                'amount' => max(0, $quote->total - $deposits->sum('amount')),
                'deposited_at' => null,
                'payable' => true,
                'paid' => false,
                'paid_at' => null,
            ];
        }

        $sections = $quote->relationLoaded('sections')
            ? $quote->sections
            : $quote->sections()->where('is_visible', true)->with('lines')->get();
        $totals = [['label' => 'Total HT', 'value' => $quote->subtotal]];
        if ($quote->discount_amount > 0) {
            $totals[] = ['label' => 'Remise ('.self::rate($quote->discount_rate).' %)', 'value' => -$quote->discount_amount];
            $totals[] = ['label' => 'Net HT', 'value' => $quote->subtotal - $quote->discount_amount];
        }

        return [
            'type' => $quote->isGrouped() ? 'Devis groupé' : 'Devis', 'number' => $quote->number, 'client' => $quote->clientDisplayName(),
            'project' => $quote->project?->name, 'title' => $quote->title, 'total' => $quote->total, 'rows' => $rows,
            'date' => $quote->issued_at,
            'sections' => $sections->map(fn ($section) => [
                'title' => $section->title,
                'lines' => $section->lines->map(fn ($l) => self::trackingLine($l))->all(),
                'subtotal' => $section->lines->sum('line_total'),
            ])->all(),
            'totals' => [...$totals, ...self::taxTotals($quote)],
        ];
    }

    /** Ligne de devis ou de facture pour le récapitulatif de la page de suivi. */
    private static function trackingLine(object $line): array
    {
        return [
            'designation' => $line->designation, 'quantity' => $line->quantity, 'unit' => $line->unit,
            'unit_price' => $line->unit_price, 'total' => $line->line_total,
        ];
    }

    /** Taxe et total final d'un devis ou d'une facture (TVA, retenue BRS ou sans taxe). */
    private static function taxTotals(Quote|Invoice $doc): array
    {
        return match ($doc->tax_mode->value) {
            'vat' => [
                ['label' => 'TVA ('.self::rate($doc->vat_rate).' %)', 'value' => $doc->tax_amount],
                ['label' => 'Total TTC', 'value' => $doc->total, 'grand' => true],
            ],
            'brs' => [
                ['label' => 'Retenue BRS ('.self::rate($doc->brs_rate).' %)', 'value' => -$doc->tax_amount],
                ['label' => 'Net à payer', 'value' => $doc->total, 'grand' => true],
            ],
            default => [['label' => 'Total', 'value' => $doc->total, 'grand' => true]],
        };
    }

    private static function rate(mixed $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 2, ',', ''), '0'), ',');
    }

    /** Suivi d'une facture ou d'une facture d'acompte : déposée = envoyée au client, payée = acquittée. */
    public static function invoiceTracking(Invoice $invoice): array
    {
        $paid = $invoice->status->value === 'paid';
        $type = $invoice->quote_deposit_id ? "Facture d'acompte" : 'Facture';

        return [
            'type' => $type, 'number' => $invoice->number ?? '(brouillon)', 'client' => $invoice->client?->name,
            'project' => $invoice->project?->name, 'title' => $invoice->title, 'total' => $invoice->total,
            'date' => $invoice->issued_at,
            'sections' => [[
                'title' => null,
                'lines' => $invoice->lines->map(fn ($l) => self::trackingLine($l))->all(),
                'subtotal' => null,
            ]],
            'totals' => [['label' => 'Total HT', 'value' => $invoice->subtotal], ...self::taxTotals($invoice)],
            'rows' => [[
                'label' => $type.' '.($invoice->number ?? '(brouillon)'),
                'amount' => $invoice->total,
                'deposited_at' => $invoice->emails->max('sent_at'),
                'payable' => true,
                'paid' => $paid,
                'paid_at' => $paid ? $invoice->paid_at : null,
            ]],
        ];
    }

    /**
     * Numéro de page « Page 3 / 5 » en bas à droite de chaque page. Écrit après le rendu, car DomPDF
     * ne connaît pas le nombre total de pages pendant la mise en page (counter(pages) en CSS donne
     * le nombre de pages déjà faites : « 1 / 1 », « 2 / 2 »…).
     */
    private static function paged(DomPdf $pdf): DomPdf
    {
        $pdf->render();
        $pdf->getDomPDF()->getCanvas()->page_script(function (int $page, int $pages, $canvas, $fontMetrics) {
            $font = $fontMetrics->getFont('DejaVu Sans');
            $text = "Page {$page} / {$pages}";
            $size = 7;
            $x = $canvas->get_width() - 14 * 72 / 25.4 - $fontMetrics->getTextWidth($text, $font, $size);
            $y = $canvas->get_height() - 5.5 * 72 / 25.4; // sous le pied de page
            $canvas->text($x, $y, $text, $font, $size, [0.42, 0.45, 0.5]);
        });

        return $pdf;
    }

    /**
     * Émetteur affiché sur un document : l'entreprise, ou pour un sous-projet réglé ainsi le client du
     * projet parent (nom, adresse, premier téléphone et e-mail, logo), sans signature, cachet, banque,
     * mentions légales ni conditions générales de l'entreprise. Instance non enregistrée.
     */
    public static function issuer(?Project $project): Company
    {
        $client = $project?->documentsClient();
        if (! $client) {
            return Company::current();
        }
        $client->loadMissing(['phones', 'emails']);

        return (new Company)->forceFill([
            'name' => $client->name,
            'address' => $client->address,
            'phone' => $client->phones->first()?->number,
            'email' => $client->emails->first()?->address,
            'logo_path' => $client->logo_path,
        ]);
    }

    private static function common(Company $company): array
    {
        return [
            // Au nom du client (sous-projet) : pas de coordonnées bancaires de l'entreprise
            'branded' => ! $company->exists,
            'company' => $company,
            'currency' => Settings::get('currency'),
            'logo' => self::dataUri('public', $company->logo_path),
        ];
    }

    /** Image intégrée au PDF (data URI) : rien n'est chargé depuis l'extérieur. */
    /**
     * Pages d'un plan à mettre dans un PDF : les aperçus faits par l'éditeur (plan, repères visibles, légende),
     * sinon le plan lui-même s'il est en image. Un plan PDF sans aperçu n'a pas d'image.
     *
     * @return list<string> images en data URI
     */
    public static function planPages(Plan $plan, int $maxBytes = 8 * 1024 * 1024): array
    {
        $pages = collect($plan->renders ?? [])->keys()->map(fn ($k) => (int) $k)->sort()->values()
            ->map(fn (int $page) => $plan->renderPath($page))->filter()
            ->filter(fn ($path) => Storage::disk(Plan::DISK)->size($path) <= $maxBytes)
            ->map(fn ($path) => self::dataUri(Plan::DISK, $path, PdfImage::PLAN_SIDE, true))->filter()->values()->all();
        if ($pages === [] && $plan->kind === 'image' && $plan->size <= $maxBytes) {
            $raw = self::dataUri(Plan::DISK, $plan->path, PdfImage::PLAN_SIDE, true);
            $pages = $raw ? [$raw] : [];
        }

        return $pages;
    }

    /** PDF d'un plan : ses pages avec repères et légende, puis la liste des équipements repérés. */
    public static function plan(Plan $plan): DomPdf
    {
        $plan->load(['project.client', 'building', 'level', 'markers.equipment.installedSystem', 'markers.installedSystem', 'markers.equipment.article', 'markers.icon']);
        $pages = self::planPages($plan);
        $markers = $plan->markers->sortBy(fn ($m) => [$m->layerId() ?? PHP_INT_MAX, $m->page, $m->label ?? $m->equipment?->name])->values();

        return self::paged(Pdf::loadView('pdf.plan', [
            ...self::common(self::issuer($plan->project)),
            'plan' => $plan,
            'pages' => $pages,
            'markers' => $markers,
            'landscape' => $plan->renders ? collect($plan->renders)->contains(fn ($r) => ($r['width'] ?? 0) > ($r['height'] ?? 0)) : false,
        ])->setPaper('a4', $plan->renders && collect($plan->renders)->contains(fn ($r) => ($r['width'] ?? 0) > ($r['height'] ?? 0)) ? 'landscape' : 'portrait'));
    }

    /** Photo de téléphone redressée (DomPDF ignore l'orientation EXIF) et réduite, préparée une fois (cache). */
    public static function dataUri(string $disk, ?string $path, int $maxSide = PdfImage::MAX_SIDE, bool $flatten = false): ?string
    {
        if (! $path) {
            return null;
        }
        $image = PdfImage::cached($disk, $path, $maxSide, $flatten);

        return $image ? 'data:'.$image[1].';base64,'.base64_encode($image[0]) : null;
    }
}
