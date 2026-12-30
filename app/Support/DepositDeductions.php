<?php

namespace App\Support;

use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\Quote;
use App\Models\QuoteDeposit;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Acomptes déjà payés sur un devis, déduits de ses factures : chacun devient un paiement de la facture
 * (`invoice_payments.quote_deposit_id`), daté du jour où l'acompte a été payé.
 *
 * Ne se déduit pas :
 *  - un acompte qui a sa propre facture d'acompte (elle est déjà comptée dans « Déjà facturé ») ;
 *  - un acompte déjà saisi à la main comme paiement d'une facture du devis (même montant) ;
 *  - tant que le devis n'est facturé qu'en partie, ce que le client doit encore de toute façon : on ne déduit
 *    que ce qui lui serait demandé deux fois (facturé + acomptes − total du devis).
 */
final class DepositDeductions
{
    /**
     * Ce qui est à déduire de cette facture (un brouillon est calculé comme s'il était émis).
     *
     * @param  array<int, int>  $taken  déjà réservé par acompte, pour enchaîner plusieurs factures sans rien enregistrer
     * @return Collection<int, array{deposit: QuoteDeposit, amount: int}>
     */
    public static function plan(Invoice $invoice, array &$taken = []): Collection
    {
        $rows = collect();
        if ($invoice->quote_deposit_id || ! in_array($invoice->status, [InvoiceStatus::Draft, InvoiceStatus::Issued, InvoiceStatus::PartiallyPaid], true)) {
            return $rows;
        }

        $left = $invoice->remainingAmount();
        foreach (self::shares($invoice) as [$quote, $share]) {
            $deposits = self::deposits($quote);
            if ($deposits->isEmpty()) {
                continue;
            }
            $applied = InvoicePayment::query()->whereIn('quote_deposit_id', $deposits->modelKeys())->get(['invoice_id', 'quote_deposit_id', 'amount']);
            $used = fn (QuoteDeposit $d) => (int) $applied->where('quote_deposit_id', $d->id)->sum('amount') + ($taken[$d->id] ?? 0);
            $twice = self::invoiced($quote, $invoice) + (int) $deposits->sum('amount') - $quote->total - (int) $deposits->sum($used);
            $open = min($left, $twice, $share - (int) $applied->where('invoice_id', $invoice->id)->sum('amount'));

            foreach ($deposits as $deposit) {
                $amount = min($open, $deposit->amount - $used($deposit));
                if ($amount <= 0) {
                    continue;
                }
                $taken[$deposit->id] = ($taken[$deposit->id] ?? 0) + $amount;
                $open -= $amount;
                $left -= $amount;
                $rows->push(['deposit' => $deposit, 'amount' => $amount]);
            }
        }

        return $rows;
    }

    /** Déduit les acomptes d'une facture émise ; renvoie le montant déduit. */
    public static function apply(Invoice $invoice, User $user): int
    {
        return DB::transaction(function () use ($invoice, $user) {
            // Verrou : deux déductions en même temps ne prennent pas deux fois le même acompte
            QuoteDeposit::query()->whereIn('quote_id', collect(self::shares($invoice))->flatMap(fn ($s) => self::family($s[0])))->lockForUpdate()->get();
            $invoice->refresh();
            if ($invoice->isDraft()) {
                return 0;
            }

            $plan = self::plan($invoice);
            foreach ($plan as ['deposit' => $deposit, 'amount' => $amount]) {
                $payment = new InvoicePayment([
                    'amount' => $amount,
                    'paid_at' => ($deposit->paid_at ?? now())->toDateString(),
                    'method' => PaymentMethod::Other,
                    'reference' => "Devis {$deposit->quote->number}",
                    'note' => "Acompte déjà payé : {$deposit->label}",
                ]);
                $payment->quote_deposit_id = $deposit->id;
                $payment->created_by = $user->id;
                $invoice->payments()->save($payment);
            }
            if ($plan->isNotEmpty()) {
                $invoice->refreshPayments();
            }

            return (int) $plan->sum('amount');
        });
    }

    /** Acomptes payés d'un devis pas encore déduits (montant), pour l'annoncer avant de facturer. */
    public static function available(Quote $quote): int
    {
        $deposits = self::deposits($quote);

        return max(0, (int) $deposits->sum('amount') - (int) InvoicePayment::query()->whereIn('quote_deposit_id', $deposits->modelKeys())->sum('amount'));
    }

    /** Un acompte déduit d'une facture ne change plus : il faut d'abord retirer ce paiement de la facture. */
    public static function ensureNotDeducted(QuoteDeposit $deposit): void
    {
        $payment = InvoicePayment::query()->where('quote_deposit_id', $deposit->id)->with('invoice')->first();
        abort_if($payment !== null, 422, "Cet acompte est déjà déduit de la facture {$payment?->invoice?->number} : retirez d'abord ce paiement de la facture.");
    }

    /**
     * Devis de la facture et part de chacun, taxe comprise.
     *
     * @return list<array{0: Quote, 1: int}>
     */
    private static function shares(Invoice $invoice): array
    {
        if ($invoice->quote_id) {
            $quote = Quote::withTrashed()->find($invoice->quote_id);

            return $quote ? [[$quote, (int) $invoice->total]] : [];
        }
        $lines = $invoice->lines()->whereNotNull('source_quote_id')->get();
        $quotes = Quote::withTrashed()->whereKey($lines->pluck('source_quote_id'))->get()->keyBy('id');

        return $lines->groupBy('source_quote_id')
            ->filter(fn ($rows, $id) => $quotes->has($id) && $invoice->subtotal > 0)
            ->map(fn ($rows, $id) => [$quotes[$id], (int) round($rows->sum('line_total') * $invoice->total / $invoice->subtotal)])
            ->values()->all();
    }

    /** @return list<int> le devis et, pour un devis groupé, les devis regroupés */
    private static function family(Quote $quote): array
    {
        return [$quote->id, ...($quote->isGrouped() ? $quote->groupedQuotes()->pluck('id')->all() : [])];
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, QuoteDeposit> acomptes payés, sans facture d'acompte ni paiement déjà saisi à la main */
    private static function deposits(Quote $quote): \Illuminate\Database\Eloquent\Collection
    {
        $family = self::family($quote);
        $deposits = QuoteDeposit::query()->whereIn('quote_id', $family)->where('is_paid', true)->where('amount', '>', 0)
            ->whereDoesntHave('invoices', fn ($q) => $q->where('status', '!=', InvoiceStatus::Cancelled->value))
            ->with('quote:id,number')->orderBy('paid_at')->orderBy('id')->get();
        if ($deposits->isEmpty()) {
            return $deposits;
        }

        $deducted = InvoicePayment::query()->whereIn('quote_deposit_id', $deposits->modelKeys())->pluck('quote_deposit_id');
        $manual = InvoicePayment::query()->whereNull('quote_deposit_id')
            ->whereHas('invoice', fn ($q) => $q->whereNull('quote_deposit_id')
                ->where(fn ($w) => $w->whereIn('quote_id', $family)->orWhereHas('lines', fn ($l) => $l->whereIn('source_quote_id', $family))))
            ->pluck('amount')->map(fn ($a) => (int) $a)->all();

        return $deposits->reject(function (QuoteDeposit $d) use ($deducted, &$manual) {
            $match = $deducted->contains($d->id) ? false : array_search($d->amount, $manual, true);
            if ($match === false) {
                return false;
            }
            unset($manual[$match]);

            return true;
        })->values();
    }

    /** Déjà facturé sur ce devis, taxe comprise : factures émises et la facture en cours, avoirs déduits. */
    private static function invoiced(Quote $quote, Invoice $current): int
    {
        $counts = fn (?Invoice $i) => $i && ($i->id === $current->id || in_array($i->status->value, InvoiceStatus::counted(), true));
        $net = (int) $quote->invoices()->get()->filter($counts)->sum(fn (Invoice $i) => $i->netSubtotal())
            + (int) $quote->groupInvoiceLines()->with('invoice')->get()->filter(fn ($l) => $counts($l->invoice))->sum(fn ($l) => $l->netTotal());

        // Entièrement facturé : le total exact, sans écart d'arrondi
        return $quote->netAmount() <= 0 || $net >= $quote->netAmount() ? $quote->total : (int) round($net * $quote->total / $quote->netAmount());
    }
}
