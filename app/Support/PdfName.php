<?php

namespace App\Support;

use App\Enums\JournalType;
use App\Models\Contract;
use App\Models\CreditNote;
use App\Models\DeliveryNote;
use App\Models\Invoice;
use App\Models\Journal;
use App\Models\Plan;
use App\Models\Project;
use App\Models\Purchase;
use App\Models\Quote;
use App\Models\ReceptionReport;
use App\Models\Sheet;

/**
 * Noms des fichiers PDF : « Date - Type de document - Nom du projet.pdf », sans les morceaux vides.
 * Factures : « Date - Facture Référence - Projet.pdf », sans description.
 * Devis, propositions techniques et rapports y ajoutent leur description (titre du document) :
 * « Date - Type - Projet - Description.pdf ».
 * - Date AAAA-MM-JJ du document (émission, livraison, rapport…), sinon du jour : les fichiers se classent dans l'ordre.
 * - Type : Devis, Facture, Rapport de maintenance, PV de réception… avec ses précisions (« Devis sans total »).
 * - Nom du projet ; sans projet, le client (ou l'objet, la personne) en tient lieu.
 * - Description : le titre du document, omise si elle est vide ou répète le type ou le projet.
 * Les caractères interdits dans un nom de fichier sont retirés ; chaque morceau est raccourci au besoin.
 */
final class PdfName
{
    private const MAX_PART = 80;

    /** @param  array<int, string|null>  $parts */
    public static function make(array $parts, string $extension = 'pdf'): string
    {
        $clean = array_values(array_filter(array_map(fn ($p) => self::clean($p), $parts), fn ($p) => $p !== ''));

        return (implode(' - ', $clean) ?: 'Document').'.'.$extension;
    }

    /** « Date - Type - Projet » ; `$project` : le premier nom non vide (projet, puis objet, client…). */
    public static function report(?\DateTimeInterface $date, string $type, ?string ...$project): string
    {
        return self::named($date, $type, $project);
    }

    /** `$type` : Proposition technique, Quantitatif… (Devis par défaut) ; `$suffix` le précise (« sans total », section). */
    public static function quote(Quote $quote, ?string $type = null, ?string $suffix = null, string $extension = 'pdf'): string
    {
        return self::named($quote->issued_at, self::type($type ?? 'Devis', $suffix),
            [$quote->project?->name, $quote->clientDisplayName()], $extension, $quote->title);
    }

    /** « Date - Facture FAC-2026-0001 - Projet » ; un brouillon n'a pas encore de référence. */
    public static function invoice(Invoice $invoice, ?string $suffix = null): string
    {
        $type = self::type($invoice->number ? "Facture {$invoice->number}" : 'Facture brouillon', $suffix);

        return self::named($invoice->issued_at, $type,
            [$invoice->project?->name, $invoice->quote?->project?->name, $invoice->client?->name]);
    }

    /** « Date - Relevé REL-2026-0001 - Client ». */
    public static function statement(\App\Models\InvoiceStatement $statement): string
    {
        return self::named($statement->issued_at, "Relevé {$statement->number}", [$statement->client?->name]);
    }

    public static function creditNote(CreditNote $note): string
    {
        $invoice = $note->invoice;

        return self::named($note->issued_at, 'Avoir',
            [$invoice?->project?->name, $invoice?->quote?->project?->name, $invoice?->title, $note->client?->name ?? $invoice?->client?->name]);
    }

    public static function deliveryNote(DeliveryNote $note): string
    {
        return self::named($note->delivered_at, $note->type?->label() ?? 'Bordereau',
            [$note->quote?->project?->name, $note->title, $note->quote?->title, $note->quote?->client?->name]);
    }

    public static function contract(Contract $contract): string
    {
        return self::named($contract->start_date, 'Contrat', [$contract->project?->name, $contract->title, $contract->client?->name]);
    }

    /** Rapport d'intervention : sans projet, le client en tient lieu ; le titre du rapport sert de description. */
    public static function journal(Journal $journal): string
    {
        return self::named($journal->date, self::journalType($journal->type),
            [$journal->project?->name, $journal->client?->name ?? $journal->project?->client?->name], description: $journal->title);
    }

    public static function receptionReport(ReceptionReport $report): string
    {
        return self::named($report->date, 'PV de réception', [$report->project?->name, $report->title, $report->client_name]);
    }

    public static function purchase(Purchase $purchase): string
    {
        return self::named($purchase->ordered_at, 'Bon de commande', [$purchase->project?->name, $purchase->title, $purchase->provider?->name]);
    }

    public static function priceRequest(Purchase $purchase): string
    {
        return self::named($purchase->price_requested_at, 'Demande de prix', [$purchase->project?->name, $purchase->title, $purchase->provider?->name]);
    }

    /** Document tiré d'un projet (Résumé, DOE, Badges…) : daté du jour de sa génération. */
    public static function project(Project $project, string $type, ?\DateTimeInterface $date = null): string
    {
        return self::named($date, $type, [$project->name]);
    }

    public static function sheet(Sheet $sheet): string
    {
        return self::named($sheet->date, 'Fiche', [$sheet->project?->name, $sheet->title]);
    }

    public static function plan(Plan $plan): string
    {
        return self::named(null, self::type('Plan', $plan->name), [$plan->project?->name]);
    }

    /** @param  array<int, string|null>  $project */
    private static function named(?\DateTimeInterface $date, string $type, array $project, string $extension = 'pdf', ?string $description = null): string
    {
        $name = collect($project)->first(fn ($p) => trim((string) $p) !== '');
        // Une description qui répète le type ou le projet (ou le client mis à sa place) n'apporte rien
        $same = fn (?string $a) => mb_strtolower(self::clean($description)) === mb_strtolower(self::clean($a));
        if ($same($name) || $same($type)) {
            $description = null;
        }

        return self::make([($date ?? now())->format('Y-m-d'), $type, $name, $description], $extension);
    }

    private static function type(string $type, ?string $suffix): string
    {
        return trim($type.' '.trim((string) $suffix));
    }

    private static function journalType(?JournalType $type): string
    {
        return match ($type) {
            JournalType::Installation => "Rapport d'installation",
            JournalType::Maintenance => 'Rapport de maintenance',
            JournalType::Repair => 'Rapport de dépannage',
            JournalType::Visit => 'Rapport de visite technique',
            JournalType::Other => 'Rapport',
            default => "Rapport d'intervention",
        };
    }

    private static function clean(?string $value): string
    {
        $value = preg_replace('/[\\\\\/:*?"<>|\x00-\x1F]+/u', ' ', (string) $value);
        $value = trim(preg_replace('/\s+/u', ' ', $value));
        if (mb_strlen($value) > self::MAX_PART) {
            $value = rtrim(mb_substr($value, 0, self::MAX_PART - 1)).'…';
        }

        // Les points restent (« S.A. ») ; seuls les espaces et tirets en bordure partent
        return trim($value, ' -');
    }
}
