<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\PrintJob */
class PrintJobResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'printer' => $this->printer ? ['id' => $this->printer->id, 'name' => $this->printer->name] : null,
            'document_id' => $this->document_id,
            'name' => $this->name,
            'copies' => $this->copies,
            'size' => $this->size,
            'status' => ['value' => $this->status, 'label' => $this->status === 'sent' ? 'Envoyée' : 'Échec'],
            'error' => $this->error,
            'creator' => $this->whenLoaded('creator', fn () => AttachmentResources::author($this->creator)),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
