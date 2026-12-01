<?php

namespace App\Http\Resources;

use App\Models\Intern;
use App\Support\InternEvaluation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Intern */
class InternResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $status = $this->status();

        return [
            'id' => $this->id,
            'firstname' => $this->firstname,
            'lastname' => $this->lastname,
            'full_name' => $this->fullName(),
            'year' => $this->year,
            'start_date' => $this->start_date?->toDateString(),
            'end_date' => $this->end_date?->toDateString(),
            'duration' => $this->duration(),
            'status' => ['value' => $status, 'label' => Intern::STATUSES[$status]],
            'user_id' => $this->user_id,
            'user' => $this->whenLoaded('user', fn () => $this->user ? AttachmentResources::author($this->user) : null),
            'school' => $this->school,
            'department' => $this->department,
            'topic' => $this->topic,
            'company_tutor' => $this->company_tutor,
            'academic_supervisor' => $this->academic_supervisor,
            'notes' => $this->notes,
            'evaluation' => InternEvaluation::normalize($this->evaluation),
            'activities_count' => $this->whenCounted('activities'),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
