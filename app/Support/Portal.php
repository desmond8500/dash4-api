<?php

namespace App\Support;

use App\Enums\InvoiceStatus;
use App\Enums\QuoteStatus;
use App\Enums\ReceptionStatus;
use App\Models\Client;
use App\Models\Document;
use App\Models\Invoice;
use App\Models\Journal;
use App\Models\Project;
use App\Models\Quote;
use App\Models\ReceptionReport;
use Illuminate\Database\Eloquent\Builder;

/**
 * Ce qu'un client voit dans son espace. Toute lecture de l'espace client passe par ces requêtes :
 *  - devis : envoyés, acceptés ou refusés (jamais brouillon ni annulé ; un devis regroupé se voit dans son groupe) ;
 *  - projets, factures, rapports, PV, documents : seulement ceux que l'équipe a rendus visibles.
 * Rapports, PV et documents : ceux d'un projet visible.
 */
final class Portal
{
    public static function quotes(Client $client): Builder
    {
        return Quote::query()->where('client_id', $client->id)->whereNull('group_quote_id')
            ->whereIn('status', [QuoteStatus::Sent->value, QuoteStatus::Accepted->value, QuoteStatus::Refused->value]);
    }

    public static function projects(Client $client): Builder
    {
        return Project::query()->where('client_id', $client->id)->where('client_visible', true);
    }

    public static function invoices(Client $client): Builder
    {
        return Invoice::query()->where('client_id', $client->id)->where('client_visible', true)
            ->whereNotIn('status', [InvoiceStatus::Draft->value, InvoiceStatus::Cancelled->value]);
    }

    public static function journals(Client $client): Builder
    {
        return Journal::query()->where('client_visible', true)->whereIn('project_id', self::projects($client)->select('id'));
    }

    public static function receptionReports(Client $client): Builder
    {
        return ReceptionReport::query()->where('client_visible', true)->where('status', '!=', ReceptionStatus::Draft->value)
            ->whereIn('project_id', self::projects($client)->select('id'));
    }

    public static function documents(Client $client): Builder
    {
        return Document::query()->where('client_visible', true)->where('documentable_type', (new Project)->getMorphClass())
            ->whereIn('documentable_id', self::projects($client)->select('id'));
    }
}
