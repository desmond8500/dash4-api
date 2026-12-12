<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\BrandHubJob — état d'un envoi au Brand Hub (contrat Upload API v1, § 6), sans enveloppe « data ». */
class BrandHubJobResource extends JsonResource
{
    public static $wrap = null;

    public function toArray(Request $request): array
    {
        $result = $this->result ?? [];

        return [
            'job_id' => $this->id,
            'status' => $this->status,
            'kind' => $this->kind,
            'format' => $this->format,
            'dry_run' => $this->dry_run,
            'assets' => $result['assets'] ?? array_map(fn ($i) => [
                'id' => $i['id'],
                'version' => $i['version'],
                'path' => $i['repo_path'],
                'sha256' => $i['file']['sha256'],
                'size' => $i['file']['size'],
            ], $this->payload['items'] ?? []),
            'valid' => $result['valid'] ?? null,
            'message' => $result['message'] ?? null,
            'github' => [
                'repository' => config('brandhub.github.repository'),
                'branch' => config('brandhub.github.branch'),
                'base_commit' => $result['base_commit'] ?? null,
                'commit_sha' => $this->commit_sha,
            ],
            'deployment' => ['status' => $this->deployment_status ?? ($this->status === 'published' ? 'pending' : null)],
            'errors' => $this->errors ?? [],
            'created_at' => $this->created_at?->toIso8601String(),
            'finished_at' => $this->finished_at?->toIso8601String(),
        ];
    }
}
