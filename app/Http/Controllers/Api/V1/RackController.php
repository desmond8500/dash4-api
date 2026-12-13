<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\SiteResource;
use App\Models\Equipment;
use App\Models\Project;
use App\Models\Rack;
use App\Models\RackItem;
use App\Support\PdfName;
use App\Support\QuotePdf;
use App\Support\RackTypes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Baies (racks) du chantier et leurs éléments. Mêmes droits que le chantier ; chaque modification
 * renvoie le chantier complet (avec `racks`), comme les bâtiments et les systèmes.
 */
class RackController extends Controller
{
    public const MIN_U = 4;

    public const MAX_U = 60;

    public function store(Request $request, Project $project): JsonResponse
    {
        abort_unless($request->user()->can('sites.create'), 403, "Vous n'avez pas le droit de faire cette action.");
        $this->authorize('manageSite', $project);
        $rack = $project->racks()->make($this->rackData($request, $project, true) + ['position' => (int) $project->racks()->max('position') + 1]);
        $rack->created_by = $request->user()->id;
        $rack->save();

        return $this->site($project)->response()->setStatusCode(201);
    }

    public function update(Request $request, Rack $rack): SiteResource
    {
        $this->authorize('manageSite', $rack->project);
        $data = $this->rackData($request, $rack->project, false);
        if (isset($data['height_u']) && ($top = (int) $rack->items()->get()->max(fn (RackItem $i) => $i->topU())) > $data['height_u']) {
            throw ValidationException::withMessages(['height_u' => "Un élément occupe l'unité {$top} : la baie doit faire au moins {$top} U."]);
        }
        $rack->update($data);

        return $this->site($rack->project);
    }

    public function destroy(Rack $rack): SiteResource
    {
        $this->authorize('deleteSite', $rack->project);
        $rack->delete();

        return $this->site($rack->project);
    }

    /** POST /racks/{rack}/items — `type`, `label`, `position_u` (U du bas), `height_u`, `face` (front|rear), `equipment_id`, `client_uuid`. */
    public function storeItem(Request $request, Rack $rack): JsonResponse
    {
        $this->authorize('manageSite', $rack->project);
        $data = $this->itemData($request, $rack, null);
        if (! empty($data['client_uuid']) && RackItem::query()->where('client_uuid', $data['client_uuid'])->exists()) {
            return $this->site($rack->project)->response();
        }
        $rack->items()->create($data);

        return $this->site($rack->project)->response()->setStatusCode(201);
    }

    public function updateItem(Request $request, RackItem $item): SiteResource
    {
        $rack = $item->rack;
        $this->authorize('manageSite', $rack->project);
        $item->update($this->itemData($request, $rack, $item));

        return $this->site($rack->project);
    }

    public function destroyItem(RackItem $item): SiteResource
    {
        $rack = $item->rack;
        $this->authorize('manageSite', $rack->project);
        $item->delete();

        return $this->site($rack->project);
    }

    /** GET /racks/{rack}/pdf — schéma de la baie (face avant, et arrière si elle est équipée). Aucun prix. */
    public function pdf(Request $request, Rack $rack): Response
    {
        $this->authorize('viewSite', $rack->project);
        $pdf = QuotePdf::rack($rack);
        $name = PdfName::project($rack->project->loadMissing('client'), 'Baie '.$rack->name);

        return $request->boolean('inline') ? $pdf->stream($name) : $pdf->download($name);
    }

    private function site(Project $project): SiteResource
    {
        return (new SiteController)->tree($project->refresh());
    }

    private function rackData(Request $request, Project $project, bool $creating): array
    {
        $levels = $project->buildings()->with('levels:id,building_id')->get()->flatMap->levels->pluck('id');
        $data = $request->validate([
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:255'],
            'height_u' => ['sometimes', 'integer', 'min:'.self::MIN_U, 'max:'.self::MAX_U],
            'depth_mm' => ['sometimes', 'nullable', 'integer', 'min:100', 'max:2000'],
            'level_id' => ['sometimes', 'nullable', 'integer', Rule::in($levels->all())],
            'room_id' => ['sometimes', 'nullable', 'integer', Rule::exists('rooms', 'id')->whereIn('level_id', $levels->all())],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'position' => ['sometimes', 'integer', 'min:0'],
        ], ['level_id.in' => "Ce niveau n'est pas sur ce chantier.", 'room_id.exists' => "Cette pièce n'est pas sur ce chantier."], ['name' => 'nom', 'height_u' => 'hauteur', 'depth_mm' => 'profondeur']);
        // Une pièce donne son niveau
        if (! empty($data['room_id'])) {
            $data['level_id'] = \App\Models\Room::query()->whereKey($data['room_id'])->value('level_id');
        }

        return $data;
    }

    private function itemData(Request $request, Rack $rack, ?RackItem $item): array
    {
        $data = $request->validate([
            'client_uuid' => ['sometimes', 'nullable', 'uuid'],
            'type' => [$item ? 'sometimes' : 'required', Rule::in(array_keys(RackTypes::TYPES))],
            'label' => ['sometimes', 'nullable', 'string', 'max:255'],
            'position_u' => [$item ? 'sometimes' : 'required', 'integer', 'min:1', 'max:'.$rack->height_u],
            'height_u' => ['sometimes', 'integer', 'min:1', 'max:'.$rack->height_u],
            'face' => ['sometimes', 'in:front,rear'],
            'color' => ['sometimes', 'nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'equipment_id' => ['sometimes', 'nullable', 'integer'],
        ], [], ['type' => 'type', 'position_u' => 'position', 'height_u' => 'hauteur', 'label' => 'nom']);

        if (! empty($data['equipment_id'])) {
            $ok = Equipment::query()->whereKey($data['equipment_id'])
                ->whereHas('installedSystem', fn ($q) => $q->where('project_id', $rack->project_id))->exists();
            if (! $ok) {
                throw ValidationException::withMessages(['equipment_id' => "Cet équipement n'est pas sur ce chantier."]);
            }
        }

        $type = $data['type'] ?? $item?->type;
        $bottom = (int) ($data['position_u'] ?? $item?->position_u);
        $height = (int) ($data['height_u'] ?? $item?->height_u ?? RackTypes::TYPES[$type][1] ?? 1);
        $face = $data['face'] ?? $item?->face ?? 'front';
        $data['height_u'] = $height;
        $top = $bottom + $height - 1;
        if ($top > $rack->height_u) {
            throw ValidationException::withMessages(['position_u' => "Dépasse le haut de la baie ({$rack->height_u} U) : l'élément irait jusqu'à l'unité {$top}."]);
        }
        $clash = $rack->items()->where('face', $face)
            ->when($item, fn ($q) => $q->whereKeyNot($item->id))
            ->get()
            ->first(fn (RackItem $other) => $bottom <= $other->topU() && $top >= $other->position_u);
        if ($clash) {
            $name = $clash->label ?: RackTypes::label($clash->type);
            $range = 'U'.$clash->position_u.($clash->height_u > 1 ? '–U'.$clash->topU() : '');
            throw ValidationException::withMessages(['position_u' => "Place prise par « {$name} » ({$range})."]);
        }

        return $data;
    }
}
