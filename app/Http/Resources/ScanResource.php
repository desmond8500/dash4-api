<?php

namespace App\Http\Resources;

use App\Models\Scan;
use App\Support\Attachable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Scan */
class ScanResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $parent = $this->status === 'attached' && $this->relationLoaded('document') && $this->document
            ? $this->document->documentable()->withTrashed()->first()
            : null;

        return [
            'id' => $this->id,
            'name' => $this->name,
            'mime_type' => $this->mime_type,
            'size' => $this->size,
            'source' => ['value' => $this->source, 'label' => Scan::SOURCES[$this->source] ?? $this->source],
            'status' => ['value' => $this->status, 'label' => Scan::STATUSES[$this->status] ?? $this->status],
            'printer' => $this->printer ? ['id' => $this->printer->id, 'name' => $this->printer->name] : null,
            'sender' => $this->sender,
            'subject' => $this->subject,
            'received_at' => $this->received_at?->toIso8601String(),
            // Fichier privé, à télécharger avec le jeton de connexion
            'file_path' => "scans/{$this->id}/file",
            'document_id' => $this->document_id,
            'attached_to' => $parent ? ['type' => Attachable::typeOf($parent), 'id' => $parent->getKey(), 'label' => Attachable::label($parent)] : null,
            'creator' => $this->whenLoaded('creator', fn () => AttachmentResources::author($this->creator)),
            'handler' => $this->whenLoaded('handler', fn () => AttachmentResources::author($this->handler)),
            'handled_at' => $this->handled_at?->toIso8601String(),
        ];
    }
}
