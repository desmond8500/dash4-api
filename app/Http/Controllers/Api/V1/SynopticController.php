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
 * building_id (un seul bâtiment, sinon tous), equipment=1 (avec les équipements), anonymous=1 (sans aucune
 * information de l'entreprise : logo, nom, coordonnées, mentions ; chantier et client gardés), inline=1 (affiché).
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
        $anonymous = $request->boolean('anonymous');
        $pdf = QuotePdf::synoptic($project, $buildingId, $withEquipment, $anonymous);
        $building = $buildingId ? $project->buildings()->find($buildingId)?->name : null;
        $type = 'Synoptique'.($anonymous ? ' anonyme' : '').($building ? ' '.$building : '').($withEquipment ? ' avec équipements' : '');
        $name = PdfName::project($project->loadMissing('client'), $type);

        return $request->boolean('inline') ? $pdf->stream($name) : $pdf->download($name);
    }
}
