<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Models\Printer
 * Les adresses de réglage (impression par e-mail, expéditeur, dossier) ne sont montrées qu'à `printing.manage`.
 */
class PrinterResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $manage = (bool) $request->user()?->can('printing.manage');

        return [
            'id' => $this->id,
            'name' => $this->name,
            'location' => $this->location,
            'model' => $this->model,
            'network_address' => $this->network_address,
            'is_default' => $this->is_default,
            'is_active' => $this->is_active,
            'can_print_by_email' => $this->canPrintByEmail(),
            'print_email' => $this->when($manage, $this->print_email),
            'scan_sender' => $this->when($manage, $this->scan_sender),
            'scan_folder' => $this->when($manage, $this->scan_folder),
            'notes' => $this->notes,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
