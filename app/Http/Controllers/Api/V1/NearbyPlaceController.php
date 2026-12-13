<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\PurchaseStatus;
use App\Enums\TaskStatus;
use App\Http\Controllers\Controller;
use App\Models\Article;
use App\Models\Project;
use App\Models\Provider;
use App\Models\Purchase;
use App\Models\Task;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lieux à rappeler sur le téléphone quand on passe à proximité (TODO mobile : rappels de proximité).
 *
 * - Chantiers (projets) où le compte a des tâches ouvertes qui lui sont affectées.
 * - Fournisseurs chez qui il y a du matériel à acheter : commandes en cours (brouillon, commandée,
 *   reçue en partie) que le compte peut voir, et, pour qui prépare les achats, les articles en stock bas.
 *
 * Aucun prix ni coût : seulement des libellés et des quantités. Les lieux sans position sont aussi
 * renvoyés (latitude nulle) pour que l'application propose de l'enregistrer.
 */
class NearbyPlaceController extends Controller
{
    private const MAX_ITEMS = 20;

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $places = [];

        // Chantiers : tâches ouvertes affectées au compte
        $tasks = Task::query()
            ->whereNotNull('project_id')
            ->whereIn('status', [TaskStatus::Todo->value, TaskStatus::InProgress->value, TaskStatus::Blocked->value])
            ->whereHas('assignees', fn ($q) => $q->whereKey($user->id))
            ->with('project:id,name,address,latitude,longitude')
            ->orderByRaw('due_date is null')->orderBy('due_date')->orderBy('id')
            ->get(['id', 'title', 'status', 'project_id', 'due_date']);
        foreach ($tasks->groupBy('project_id') as $projectTasks) {
            /** @var Project|null $project */
            $project = $projectTasks->first()->project;
            if (! $project) {
                continue;
            }
            $places[] = $this->place('project', $project->id, $project->name, $project->address, $project->latitude, $project->longitude,
                $projectTasks->map(fn (Task $t) => [
                    'kind' => 'task',
                    'id' => $t->id,
                    'title' => $t->title,
                    'detail' => $t->status->label().($t->due_date ? ' · pour le '.$t->due_date->format('d/m') : ''),
                ])->all());
        }

        // Fournisseurs : commandes en cours et stock bas
        if ($user->can('viewAny', Provider::class)) {
            $byProvider = [];
            if ($user->canAny(['purchases.view', 'purchases.view.own'])) {
                Purchase::query()
                    ->whereNotNull('provider_id')
                    ->whereIn('status', [PurchaseStatus::Draft->value, PurchaseStatus::Ordered->value, PurchaseStatus::PartiallyReceived->value])
                    ->when(! $user->can('purchases.view'), fn ($q) => $q->where('created_by', $user->id))
                    ->withCount('lines')
                    ->orderBy('id')
                    ->get(['id', 'number', 'title', 'status', 'provider_id'])
                    ->each(function (Purchase $p) use (&$byProvider) {
                        $byProvider[$p->provider_id][] = [
                            'kind' => 'purchase',
                            'id' => $p->id,
                            'title' => trim(($p->number ?? 'Commande').($p->title ? ' – '.$p->title : '')),
                            'detail' => $p->status->label().' · '.$p->lines_count.' '.($p->lines_count > 1 ? 'articles' : 'article'),
                        ];
                    });
            }
            if ($user->can('purchases.create')) {
                Article::query()->low()->whereNotNull('provider_id')->where('is_active', true)
                    ->orderBy('designation')
                    ->get(['id', 'designation', 'reference', 'unit', 'quantity', 'min_quantity', 'provider_id'])
                    ->each(function (Article $a) use (&$byProvider) {
                        $byProvider[$a->provider_id][] = [
                            'kind' => 'article',
                            'id' => $a->id,
                            'title' => $a->designation,
                            'detail' => 'Stock bas : '.$this->qty($a->quantity).' '.($a->unit ?: 'u').' (seuil '.$this->qty($a->min_quantity).')',
                        ];
                    });
            }
            if ($byProvider) {
                Provider::query()->whereIn('id', array_keys($byProvider))->orderBy('name')
                    ->get(['id', 'name', 'address', 'latitude', 'longitude'])
                    ->each(function (Provider $p) use (&$places, $byProvider) {
                        $places[] = $this->place('provider', $p->id, $p->name, $p->address, $p->latitude, $p->longitude, $byProvider[$p->id]);
                    });
            }
        }

        return response()->json(['data' => $places, 'meta' => ['generated_at' => now()->toIso8601String()]]);
    }

    /** @param list<array{kind: string, id: int, title: string, detail: string}> $items */
    private function place(string $type, int $id, string $name, ?string $address, mixed $lat, mixed $lng, array $items): array
    {
        return [
            'key' => "{$type}-{$id}",
            'type' => $type,
            'id' => $id,
            'name' => $name,
            'address' => $address,
            'latitude' => $lat !== null ? (float) $lat : null,
            'longitude' => $lng !== null ? (float) $lng : null,
            'count' => count($items),
            'items' => array_slice($items, 0, self::MAX_ITEMS),
        ];
    }

    private function qty(mixed $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 2, ',', ' '), '0'), ',');
    }
}
