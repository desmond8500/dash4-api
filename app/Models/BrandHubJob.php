<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Travail de publication d'une maquette ou d'une archive vers le Brand Hub.
 * États : queued, validating, publishing, published, dry_run_complete, failed.
 */
class BrandHubJob extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id', 'brand_hub_token_id', 'idempotency_key', 'request_hash', 'kind', 'format', 'dry_run', 'status',
        'payload', 'result', 'errors', 'commit_sha', 'deployment_status', 'deployment_checked_at', 'started_at', 'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'dry_run' => 'boolean',
            'payload' => 'array',
            'result' => 'array',
            'errors' => 'array',
            'deployment_checked_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public static function newId(): string
    {
        return 'job_'.Str::lower((string) Str::ulid());
    }

    public function token(): BelongsTo
    {
        return $this->belongsTo(BrandHubToken::class, 'brand_hub_token_id');
    }

    public function workDir(): string
    {
        return config('brandhub.work_dir').'/'.$this->id;
    }
}
