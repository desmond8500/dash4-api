<?php

namespace App\Http\Resources;

use App\Models\BadgeHolder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

/** @mixin \App\Models\BadgeHolder */
class BadgeHolderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'firstname' => $this->firstname,
            'lastname' => $this->lastname,
            'full_name' => $this->fullName(),
            'photo_url' => $this->photo_path ? Storage::disk('public')->url($this->photo_path) : null,
            'job_title' => $this->job_title,
            'department' => $this->department,
            'division' => $this->division,
            'client_id' => $this->client_id,
            'client' => $this->whenLoaded('client', fn () => $this->client ? ['id' => $this->client->id, 'name' => $this->client->name] : null),
            'company_name' => $this->company_name,
            'company' => $this->relationLoaded('client') && $this->client ? $this->client->name : $this->company_name,
            'employee_number' => $this->employee_number,
            'phone' => $this->phone,
            'email' => $this->email,
            'blood_group' => $this->blood_group,
            'emergency_contact' => $this->emergency_contact,
            'extra_1' => $this->extra_1,
            'extra_2' => $this->extra_2,
            'status' => ['value' => $this->status, 'label' => BadgeHolder::STATUSES[$this->status] ?? $this->status],
            'left_at' => $this->left_at?->toDateString(),
            'notes' => $this->notes,
            'active_badges_count' => $this->whenCounted('activeBadges'),
            'badges' => BadgeResource::collection($this->whenLoaded('badges')),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
