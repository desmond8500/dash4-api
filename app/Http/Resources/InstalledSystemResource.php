<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\InstalledSystem */
class InstalledSystemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'project_id' => $this->project_id,
            'building_id' => $this->building_id,
            'system_id' => $this->system_id,
            'system' => $this->whenLoaded('system', fn () => $this->system ? [
                'id' => $this->system->id, 'name' => $this->system->name, 'icon' => $this->system->icon,
                // Documents de référence du catalogue (fiches, schémas types)
                'documents_count' => $this->system->documents()->count(),
            ] : null),
            // Documents propres à ce système sur ce chantier
            'documents_count' => $this->documents()->count(),
            'name' => $this->name,
            'description' => $this->description,
            'position' => $this->position,
            'progress' => $this->progress,
            // Avancement calculé depuis l'état des équipements
            'auto_progress' => (bool) $this->auto_progress,
            'progress_entries' => $this->whenLoaded('progressEntries', fn () => $this->progressEntries->take(20)->map(fn ($p) => [
                'id' => $p->id,
                'date' => $p->date?->toDateString(),
                'percent' => $p->percent,
                'note' => $p->note,
                // « equipment » : calculé depuis les équipements ; null : saisi
                'source' => $p->source,
                'creator' => AttachmentResources::author($p->creator),
            ])->values()),
            'equipment' => EquipmentResource::collection($this->whenLoaded('equipment')),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
