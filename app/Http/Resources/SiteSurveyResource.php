<?php

namespace App\Http\Resources;

use App\Models\Article;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Visite de chantier. Les nœuds portent l'article choisi (désignation, référence, unité) : jamais de prix ni de
 * coût, la carte se remplit aussi sur le téléphone d'un technicien.
 *
 * @mixin \App\Models\SiteSurvey
 */
class SiteSurveyResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $nodes = $this->nodes ?? [];
        $ids = array_values(array_unique(array_filter(array_column($nodes, 'article_id'))));
        $articles = $ids ? Article::withTrashed()->whereIn('id', $ids)->get(['id', 'designation', 'reference', 'unit'])->keyBy('id') : collect();

        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'title' => $this->title,
            'client_id' => $this->client_id,
            'client' => $this->whenLoaded('client', fn () => $this->client ? ['id' => $this->client->id, 'name' => $this->client->name] : null),
            'project_id' => $this->project_id,
            'project' => $this->whenLoaded('project', fn () => $this->project ? ['id' => $this->project->id, 'name' => $this->project->name] : null),
            'prospect' => [
                'name' => $this->prospect['name'] ?? null,
                'contact_name' => $this->prospect['contact_name'] ?? null,
                'phone' => $this->prospect['phone'] ?? null,
                'email' => $this->prospect['email'] ?? null,
            ],
            'address' => $this->address,
            'visited_at' => $this->visited_at?->toDateString(),
            'notes' => $this->notes,
            'nodes' => array_map(function (array $n) use ($articles) {
                $a = $n['article_id'] ? $articles->get($n['article_id']) : null;

                return [...$n, 'article' => $a ? ['id' => $a->id, 'designation' => $a->designation, 'reference' => $a->reference, 'unit' => $a->unit] : null];
            }, $nodes),
            'revision' => $this->revision,
            'quote_id' => $this->quote_id,
            'quote' => $this->whenLoaded('quote', fn () => $this->quote ? ['id' => $this->quote->id, 'number' => $this->quote->number] : null),
            'created_by' => $this->created_by,
            'creator' => $this->whenLoaded('creator', fn () => $this->creator ? AttachmentResources::author($this->creator) : null),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'deleted_at' => $this->deleted_at?->toIso8601String(),
        ];
    }
}
