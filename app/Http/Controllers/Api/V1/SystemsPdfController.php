<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Support\PdfName;
use App\Support\QuotePdf;
use App\Support\SystemsReport;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * GET /api/v1/projects/{project}/systems-pdf — systèmes du chantier en PDF : mode=both (défaut),
 * merged (fusionné) ou levels (détaillé par niveau) ; system_id (un seul système, sinon tous) ;
 * inline=1 (affiché). Sans les équipements retirés, aucun prix.
 */
class SystemsPdfController extends Controller
{
    public function __invoke(Request $request, Project $project): Response
    {
        $this->authorize('viewSite', $project);
        $data = $request->validate([
            'mode' => ['sometimes', Rule::in(SystemsReport::MODES)],
            'system_id' => ['sometimes', 'nullable', 'integer', Rule::exists('installed_systems', 'id')->where('project_id', $project->id)->whereNull('deleted_at')],
        ], ['system_id.exists' => "Ce système n'est pas sur ce projet."]);
        $mode = $data['mode'] ?? 'both';
        $systemId = isset($data['system_id']) ? (int) $data['system_id'] : null;

        $pdf = QuotePdf::siteSystems($project, $systemId, $mode);
        $system = $systemId ? $project->installedSystems()->find($systemId)?->name : null;
        $type = ($system ? 'Système '.$system : 'Systèmes').['both' => '', 'merged' => ' fusionné', 'levels' => ' par niveau'][$mode];
        $name = PdfName::project($project->loadMissing('client'), $type);

        return $request->boolean('inline') ? $pdf->stream($name) : $pdf->download($name);
    }
}
