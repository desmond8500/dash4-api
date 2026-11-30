<?php

namespace App\Http\Resources;

use App\Support\BadgeLayout;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

/** @mixin \App\Models\BadgeTemplate */
class BadgeTemplateResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $url = fn (?string $path) => $path ? Storage::disk('public')->url($path) : null;
        [$w, $h] = BadgeLayout::size($this->orientation ?? 'landscape');

        return [
            'id' => $this->id,
            'client_id' => $this->client_id,
            'client' => $this->whenLoaded('client', fn () => $this->client ? ['id' => $this->client->id, 'name' => $this->client->name] : null),
            'project_id' => $this->project_id,
            'project' => $this->whenLoaded('project', fn () => $this->project ? ['id' => $this->project->id, 'name' => $this->project->name] : null),
            'name' => $this->name,
            'description' => $this->description,
            'orientation' => $this->orientation,
            'width_mm' => $w,
            'height_mm' => $h,
            'has_back' => (bool) $this->has_back,
            'primary_color' => $this->primary_color,
            'text_color' => $this->text_color,
            'title' => $this->title,
            'subtitle' => $this->subtitle,
            'fields' => $this->printedFields(),
            'footer' => $this->footer,
            // Mise en page enregistrée, ou celle reprise des réglages d'avant
            'front_layout' => BadgeLayout::front($this->resource),
            'back_layout' => $this->back_layout ?? [],
            'has_custom_layout' => $this->front_layout !== null,
            'number_format' => $this->number_format,
            'next_number' => $this->next_number,
            'next_number_preview' => BadgeLayout::formatNumber($this->number_format ?: '{####}', (int) $this->next_number),
            'default_validity_months' => $this->default_validity_months,
            'logo_url' => $url($this->logo_path),
            'background_url' => $url($this->background_path),
            'back_background_url' => $url($this->back_background_path),
            'active_badges_count' => $this->whenCounted('activeBadges'),
            'to_print_count' => $this->whenCounted('toPrintBadges'),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
