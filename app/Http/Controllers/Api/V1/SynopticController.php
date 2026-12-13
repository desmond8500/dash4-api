<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Support\PdfName;
use App\Support\QuotePdf;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * GET /api/v1/projects/{project}/synoptic — synoptique des bâtiments en PDF :
 * building_id (un seul bâtiment, sinon tous), equipment=1 (avec les équipements), inline=1 (affiché).
 */
class SynopticController extends Controller
{
    public function __invoke(Request $request, Project $project): Response
    {
        $this->authorize('viewSite', $project);
        $data = $request->validate([
            'building_id' => ['sometimes', 'nullable', 'integer', Rule::exists('buildings', 'id')->where('project_id', $project->id)->whereNull('deleted_at')],
        ], ['building_id.exists' => "Ce bâtiment n'est pas sur ce projet."]);
        $buildingId = isset($data['building_id']) ? (int) $data['building_id'] : null;
        $withEquipment = $request->boolean('equipment');
        $pdf = QuotePdf::synoptic($project, $buildingId, $withEquipment);
        $building = $buildingId ? $project->buildings()->find($buildingId)?->name : null;
        $name = PdfName::project($project->loadMissing('client'), 'Synoptique'.($building ? ' '.$building : '').($withEquipment ? ' avec équipements' : ''));

        return $request->boolean('inline') ? $pdf->stream($name) : $pdf->download($name);
    }
}
