<?php

namespace App\Support;

use App\Models\Invoice;
use App\Models\InvoiceStatement;
use App\Models\Quote;
use Illuminate\Support\Collection;

/**
 * Projets d'un document dans son e-mail : « Devis DEV-2026-0001 — Projet Siège — Vidéosurveillance » en objet,
 * « , projet « Siège » » dans le texte. Un document groupé cite tous ses projets ; sans projet, rien n'est ajouté.
 */
final class MailProjects
{
    /** Au-delà, l'objet donne le nombre des autres projets ; le texte, lui, les cite tous. */
    private const MAX_IN_SUBJECT = 3;

    /** @param  Collection<int, string>  $names */
    private function __construct(private readonly Collection $names) {}

    public static function named(?string ...$names): self
    {
        return new self(collect($names)->map(fn ($n) => trim((string) $n))->filter()->unique()->values());
    }

    /** Projet du devis et, pour un devis groupé, ceux des devis regroupés. */
    public static function quote(Quote $quote): self
    {
        $quote->loadMissing(['project', 'groupedQuotes.project']);

        return self::named($quote->project?->name, ...$quote->groupedQuotes->map(fn (Quote $q) => $q->project?->name)->all());
    }

    /** Projet de la facture (sinon de son devis) et, pour une facture groupée, ceux des devis facturés. */
    public static function invoice(Invoice $invoice): self
    {
        $invoice->loadMissing(['project', 'quote.project', 'lines.sourceQuote.project']);

        return self::named($invoice->project?->name ?? $invoice->quote?->project?->name, ...$invoice->lines->map(fn ($l) => $l->sourceQuote?->project?->name)->all());
    }

    public static function statement(InvoiceStatement $statement): self
    {
        return self::named(...$statement->countedInvoices()->flatMap(fn (Invoice $i) => self::invoice($i)->names)->all());
    }

    /** Objet : document, projets, puis titre (omis s'il répète le projet). */
    public function subject(string $document, ?string $title = null): string
    {
        $shown = $this->names->take(self::MAX_IN_SUBJECT);
        $others = $this->names->count() - $shown->count();
        $projects = match (true) {
            $shown->isEmpty() => null,
            $others > 0 => 'Projets '.$shown->implode(', ').' et '.$others.($others > 1 ? ' autres' : ' autre'),
            default => ($shown->count() > 1 ? 'Projets ' : 'Projet ').$shown->join(', ', ' et '),
        };

        return collect([$document, $projects, $this->repeats($title) ? null : $title])->filter()->implode(' — ');
    }

    /** Suite de phrase : « , projet « Siège » » ou « , projets « Siège » et « Agence » » ; vide sans projet. */
    public function text(): string
    {
        return $this->names->isEmpty() ? '' : ', '.$this->label();
    }

    /** « projet « Siège » » ; vide sans projet. */
    public function label(): string
    {
        return $this->names->isEmpty() ? ''
            : ($this->names->count() > 1 ? 'projets ' : 'projet ').$this->names->map(fn ($n) => "« {$n} »")->join(', ', ' et ');
    }

    /** Le titre du document est déjà le nom de son projet. */
    public function repeats(?string $title): bool
    {
        return $this->names->count() === 1 && mb_strtolower(trim((string) $title)) === mb_strtolower($this->names->first());
    }
}
