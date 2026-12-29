<?php

namespace App\Support;

use App\Enums\InvoiceStatus;
use App\Enums\QuoteKind;
use App\Enums\QuoteStatus;
use App\Models\Quote;
use App\Models\QuoteLine;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Devis groupés : un devis groupé regroupe plusieurs petits devis d'un même client pour les facturer en
 * une fois. Chaque devis regroupé y a une ligne « Devis N° — objet » au montant net HT du devis
 * (quantité 1, coefficient 1), tenue à jour tant que le devis groupé est modifiable. Les taxes et la
 * remise du devis groupé s'appliquent ensuite à l'ensemble. Le devis groupé se facture comme un devis
 * ordinaire ; les devis regroupés ne se facturent plus séparément.
 */
final class GroupedQuotes
{
    public const SECTION_TITLE = 'Devis regroupés';

    /** Statuts des devis que l'on peut regrouper. */
    public const GROUPABLE_STATUSES = [QuoteStatus::Draft, QuoteStatus::Sent, QuoteStatus::Accepted];

    /** Devis du client que l'on peut ajouter à un devis groupé (ou déjà dans $groupId). */
    public static function candidates(int $clientId, ?int $groupId = null): Builder
    {
        return Quote::query()
            ->where('client_id', $clientId)
            ->where('kind', QuoteKind::Standard->value)
            ->whereIn('status', array_map(fn ($s) => $s->value, self::GROUPABLE_STATUSES))
            ->where(fn ($q) => $q->whereNull('group_quote_id')->when($groupId, fn ($w) => $w->orWhere('group_quote_id', $groupId)))
            ->whereDoesntHave('invoices', fn ($q) => $q->where('status', '!=', InvoiceStatus::Cancelled->value))
            ->whereDoesntHave('groupInvoiceLines.invoice', fn ($q) => $q->where('status', '!=', InvoiceStatus::Cancelled->value));
    }

    /**
     * Ajoute des devis au devis groupé.
     *
     * @param  list<int>  $ids
     */
    public static function attach(Quote $group, array $ids): void
    {
        self::ensureGroup($group);
        $quotes = Quote::query()->whereIn('id', $ids)->get();
        abort_if($quotes->count() !== count(array_unique($ids)), 404, 'Devis introuvable.');

        $allowed = self::candidates($group->client_id, $group->id)->whereIn('id', $ids)->pluck('id')->all();
        foreach ($quotes as $quote) {
            abort_if($quote->id === $group->id || $quote->isGrouped(), 422, "Le devis {$quote->number} est un devis groupé : il ne peut pas être regroupé.");
            abort_if($quote->client_id !== $group->client_id, 422, "Le devis {$quote->number} n'est pas du même client que le devis groupé.");
            abort_if($quote->group_quote_id && $quote->group_quote_id !== $group->id, 422, "Le devis {$quote->number} est déjà dans le devis groupé {$quote->groupQuote?->number}.");
            abort_unless(in_array($quote->status, self::GROUPABLE_STATUSES, true), 422, "Le devis {$quote->number} est « {$quote->status->label()} » : il ne peut pas être regroupé.");
            abort_unless(in_array($quote->id, $allowed, true), 422, "Le devis {$quote->number} est déjà facturé : il ne peut pas être regroupé.");
        }

        DB::transaction(function () use ($group, $quotes) {
            Quote::query()->whereIn('id', $quotes->pluck('id'))->update(['group_quote_id' => $group->id]);
            self::sync($group);
        });
    }

    /** Retire un devis du devis groupé. */
    public static function detach(Quote $group, Quote $quote): void
    {
        self::ensureGroup($group);
        abort_unless($quote->group_quote_id === $group->id, 404, "Le devis {$quote->number} n'est pas dans ce devis groupé.");

        DB::transaction(function () use ($group, $quote) {
            $quote->forceFill(['group_quote_id' => null])->saveQuietly();
            self::sync($group);
        });
    }

    /** Met à jour les lignes du devis groupé si on peut encore le modifier (brouillon ou envoyé). */
    public static function syncIfEditable(?Quote $group): void
    {
        if ($group && in_array($group->status, [QuoteStatus::Draft, QuoteStatus::Sent], true)) {
            self::sync($group);
        }
    }

    /**
     * Une ligne par devis regroupé (dans la section « Devis regroupés », créée au besoin) ;
     * les lignes des devis retirés disparaissent, les autres lignes du devis groupé restent.
     */
    public static function sync(Quote $group): void
    {
        $quotes = $group->groupedQuotes()->with('project:id,name')->get();
        $section = $group->sections()->where('title', self::SECTION_TITLE)->first()
            ?? $group->sections()->create(['title' => self::SECTION_TITLE, 'position' => 0]);

        $lines = QuoteLine::query()->whereIn('quote_section_id', $group->sections()->select('id'))->whereNotNull('source_quote_id')->get();
        $lines->whereNotIn('source_quote_id', $quotes->pluck('id'))->each->delete();

        foreach ($quotes->values() as $i => $quote) {
            $line = $lines->firstWhere('source_quote_id', $quote->id) ?? $section->lines()->make();
            $line->fill([
                'position' => $i,
                'designation' => "Devis {$quote->number} — {$quote->title}",
                'reference' => collect([
                    $quote->issued_at ? 'Du '.$quote->issued_at->format('d/m/Y') : null,
                    $quote->project?->name ? 'Projet '.$quote->project->name : null,
                ])->filter()->implode(' · ') ?: null,
                'category' => 'other',
                'quantity' => 1,
                'unit_cost' => $quote->subtotal - $quote->discount_amount,
                'coefficient' => 1,
            ]);
            $line->source_quote_id = $quote->id;
            $line->quote_section_id ??= $section->id;
            $line->save();
        }

        $group->recalculate();
    }

    /** Les lignes d'un devis regroupé se changent depuis ce devis, pas dans le devis groupé. */
    public static function ensureNotSourceLine(QuoteLine $line): void
    {
        if ($line->source_quote_id) {
            $number = Quote::withTrashed()->whereKey($line->source_quote_id)->value('number');
            abort(422, "Cette ligne reprend le devis {$number} : modifiez ce devis, ou retirez-le du devis groupé.");
        }
    }

    /** Un devis regroupé se facture avec son devis groupé. */
    public static function ensureNotInGroup(Quote $quote): void
    {
        if ($quote->group_quote_id) {
            abort(422, "Ce devis est regroupé dans le devis {$quote->groupQuote?->number} : facturez le devis groupé.");
        }
    }

    private static function ensureGroup(Quote $group): void
    {
        abort_unless($group->isGrouped(), 422, "Ce devis n'est pas un devis groupé.");
        QuoteEditing::ensureEditable($group);
    }
}
