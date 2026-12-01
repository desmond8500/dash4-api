<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\InternActivity */
class InternActivityResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'intern_id' => $this->intern_id,
            'date' => $this->date?->toDateString(),
            'title' => $this->title,
            'description' => $this->description,
            'project' => $this->project ? ['id' => $this->project->id, 'name' => $this->project->name] : null,
            'creator' => $this->whenLoaded('creator', fn () => $this->creator ? AttachmentResources::author($this->creator) : null),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
