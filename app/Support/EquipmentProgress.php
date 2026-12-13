<?php

namespace App\Support;

use App\Enums\EquipmentStatus;
use App\Models\Equipment;
use App\Models\InstalledSystem;
use App\Models\SystemProgress;

/**
 * Avancement d'un système installé calculé depuis l'état de ses équipements (pondéré par la quantité) :
 * prévu 0 %, posé 60 %, en panne 60 % (posé, à reprendre), mis en service 100 % ; les équipements déposés
 * ne comptent pas. Chaque changement d'équipement ajoute (ou remplace, le même jour) un relevé « calculé » :
 * l'avancement reste celui du relevé le plus récent, un relevé saisi à la main après passe donc devant.
 * Désactivable par système (`auto_progress`). Même pondération que `equipmentProgress` de @dash4/shared.
 */
class EquipmentProgress
{
    public const WEIGHTS = [
        'planned' => 0,
        'installed' => 60,
        'faulty' => 60,
        'commissioned' => 100,
    ];

    /** @var array<int, true> Systèmes à recalculer à la fin de la requête. */
    private static array $pending = [];

    /** Oublie les systèmes en attente (tests). */
    public static function reset(): void
    {
        self::$pending = [];
    }

    /** Appelé par les événements des équipements : le calcul est fait une fois, après tous les changements. */
    public static function touch(?int $installedSystemId): void
    {
        if ($installedSystemId) {
            self::$pending[$installedSystemId] = true;
        }
    }

    /** Recalcule les systèmes touchés (avant de renvoyer le chantier, et en fin de requête). */
    public static function flush(): void
    {
        $ids = array_keys(self::$pending);
        self::$pending = [];
        if ($ids) {
            InstalledSystem::query()->whereKey($ids)->get()->each(fn (InstalledSystem $s) => self::apply($s));
        }
    }

    /** @return array{percent: int, counts: array<string, int>, total: int}|null null sans équipement à compter */
    public static function compute(InstalledSystem $system): ?array
    {
        $counts = ['planned' => 0, 'installed' => 0, 'faulty' => 0, 'commissioned' => 0];
        $system->equipment()->getQuery()->toBase()->whereNull('deleted_at')
            ->selectRaw('status, sum(quantity) as n')->groupBy('status')->get()
            ->each(function ($row) use (&$counts) {
                if (isset($counts[$row->status])) {
                    $counts[$row->status] += (int) $row->n;
                }
            });
        $total = array_sum($counts);
        if ($total === 0) {
            return null;
        }
        $score = 0;
        foreach ($counts as $status => $n) {
            $score += $n * self::WEIGHTS[$status];
        }

        return ['percent' => (int) floor($score / $total), 'counts' => $counts, 'total' => $total];
    }

    public static function note(array $result): string
    {
        $c = $result['counts'];
        $parts = array_filter([
            $c['commissioned'] ? "{$c['commissioned']} mis en service" : null,
            $c['installed'] ? "{$c['installed']} posé".($c['installed'] > 1 ? 's' : '') : null,
            $c['faulty'] ? "{$c['faulty']} en panne" : null,
            $c['planned'] ? "{$c['planned']} prévu".($c['planned'] > 1 ? 's' : '') : null,
        ]);

        return 'Calculé depuis les équipements : '.implode(', ', $parts)." (sur {$result['total']}).";
    }

    /** Enregistre l'avancement calculé si le système le permet et qu'il a changé. */
    public static function apply(InstalledSystem $system): void
    {
        if (! $system->auto_progress) {
            return;
        }
        $result = self::compute($system);
        if ($result === null) {
            return;
        }
        $latest = $system->progressEntries()->first();
        // Rien de neuf (ou tout est encore prévu et aucun relevé) : pas de relevé de plus
        if (($latest && $latest->percent === $result['percent'] && $latest->source === 'equipment') || (! $latest && $result['percent'] === 0)) {
            return;
        }
        // Un seul relevé calculé par jour : celui du jour est remplacé (et passe devant un relevé manuel plus ancien)
        $system->progressEntries()->where('source', 'equipment')->whereDate('date', today())->delete();
        $entry = new SystemProgress(['date' => today(), 'percent' => $result['percent'], 'note' => self::note($result)]);
        $entry->source = 'equipment';
        $entry->installed_system_id = $system->id;
        $entry->created_by = auth()->id();
        $entry->save();
        $latest = $system->progressEntries()->first();
        $system->forceFill(['progress' => $latest?->percent ?? 0])->save();
    }

    /** Équipement modifié : son système (et l'ancien, s'il a changé de système). */
    public static function equipmentChanged(Equipment $equipment): void
    {
        self::touch($equipment->installed_system_id);
        if ($equipment->wasChanged('installed_system_id')) {
            self::touch($equipment->getOriginal('installed_system_id'));
        }
    }

    public static function weightOf(EquipmentStatus $status): ?int
    {
        return self::WEIGHTS[$status->value] ?? null;
    }
}
