<?php

namespace App\Http\Resources;

use App\Models\Badge;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

/**
 * @mixin \App\Models\Badge
 * Les champs de la personne (prénom, nom, fonction…) sont repris de sa fiche, aux mêmes clés qu'avant.
 */
class BadgeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $h = $this->holder;

        return [
            'id' => $this->id,
            'badge_holder_id' => $this->badge_holder_id,
            'badge_template_id' => $this->badge_template_id,
            'template' => $this->whenLoaded('template', fn () => $this->template ? ['id' => $this->template->id, 'name' => $this->template->name] : null),
            'project_id' => $this->project_id,
            'project' => $this->whenLoaded('project', fn () => $this->project ? ['id' => $this->project->id, 'name' => $this->project->name] : null),
            'client_id' => $this->client_id,
            'client' => $this->whenLoaded('client', fn () => $this->client ? ['id' => $this->client->id, 'name' => $this->client->name] : null),
            'number' => $this->number,
            'status' => ['value' => $this->status, 'label' => Badge::STATUSES[$this->status] ?? $this->status],
            'is_active' => $this->isActive(),
            'firstname' => $h?->firstname,
            'lastname' => $h?->lastname,
            'full_name' => $h?->fullName() ?? '',
            'job_title' => $h?->job_title,
            'department' => $h?->department,
            'division' => $h?->division,
            'employee_number' => $h?->employee_number,
            'company' => $h ? ($h->client?->name ?? $h->company_name) : null,
            'address' => $h?->notes,
            'photo_url' => $h?->photo_path ? Storage::disk('public')->url($h->photo_path) : null,
            'valid_until' => $this->valid_until?->toDateString(),
            'printed_at' => $this->printed_at?->toIso8601String(),
            'given_at' => $this->given_at?->toIso8601String(),
            'returned_at' => $this->returned_at?->toIso8601String(),
            'events' => $this->whenLoaded('events', fn () => $this->events->map(fn ($e) => [
                'status' => ['value' => $e->status, 'label' => Badge::STATUSES[$e->status] ?? $e->status],
                'note' => $e->note,
                'creator' => $e->creator ? AttachmentResources::author($e->creator) : null,
                'created_at' => $e->created_at?->toIso8601String(),
            ])),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
