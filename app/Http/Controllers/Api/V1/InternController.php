<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\InternActivityResource;
use App\Http\Resources\InternResource;
use App\Models\Intern;
use App\Models\InternActivity;
use App\Support\InternActivities;
use App\Support\QuotePdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Stagiaires (`interns.*`) : fiche (prénom, nom, année, dates du stage, compte Dash4 facultatif), activités
 * (notées par le tuteur, tâches et journaux repris de Dash4), rapport de stage et attestation en PDF.
 */
class InternController extends Controller
{
    /** GET /api/v1/interns — `search`, `year`, `status` (upcoming, current, done). */
    public function index(Request $request): JsonResponse
    {
        $this->allow($request, 'interns.view');
        $today = today()->toDateString();
        $status = $request->input('status');
        $interns = Intern::query()->with('user:id,firstname,lastname')->withCount('activities')
            ->when($request->filled('year'), fn ($q) => $q->where('year', $request->integer('year')))
            ->when($status === 'upcoming', fn ($q) => $q->whereDate('start_date', '>', $today))
            ->when($status === 'current', fn ($q) => $q->whereDate('start_date', '<=', $today)->whereDate('end_date', '>=', $today))
            ->when($status === 'done', fn ($q) => $q->whereDate('end_date', '<', $today))
            ->when($request->filled('search'), function ($q) use ($request) {
                $like = '%'.$request->string('search').'%';
                $q->where(fn ($w) => $w->where('lastname', 'like', $like)->orWhere('firstname', 'like', $like));
            })
            ->orderByDesc('start_date')->orderBy('lastname')->get();

        return response()->json([
            'data' => InternResource::collection($interns)->resolve($request),
            'meta' => ['years' => Intern::query()->distinct()->orderByDesc('year')->pluck('year')],
        ]);
    }

    public function show(Request $request, Intern $intern): InternResource
    {
        $this->allow($request, 'interns.view');

        return new InternResource($intern->load('user:id,firstname,lastname')->loadCount('activities'));
    }

    public function store(Request $request): JsonResponse
    {
        $this->allow($request, 'interns.create');
        $intern = new Intern($this->validated($request, true));
        $intern->created_by = $request->user()->id;
        $intern->save();

        return (new InternResource($intern->load('user:id,firstname,lastname')))->response()->setStatusCode(201);
    }

    public function update(Request $request, Intern $intern): InternResource
    {
        $this->allow($request, 'interns.update');
        $intern->update($this->validated($request, false, $intern));

        return new InternResource($intern->refresh()->load('user:id,firstname,lastname')->loadCount('activities'));
    }

    public function destroy(Request $request, Intern $intern): JsonResponse
    {
        $this->allow($request, 'interns.delete');
        $intern->delete();

        return response()->json(['message' => 'Stagiaire supprimé.']);
    }

    /**
     * GET /api/v1/interns/{id}/activities — sur la période du stage : activités notées (`manual`), tâches du
     * compte lié (`tasks`), journaux où il est intervenant (`journals`), projets concernés (`projects`).
     */
    public function activities(Request $request, Intern $intern): JsonResponse
    {
        $this->allow($request, 'interns.view');
        $a = InternActivities::for($intern);

        return response()->json(['data' => [
            'manual' => InternActivityResource::collection($a['manual'])->resolve($request),
            'tasks' => $a['tasks']->map(fn ($t) => [
                'id' => $t->id, 'title' => $t->title, 'status' => ['value' => $t->status->value, 'label' => $t->status->label()],
                'date' => ($t->starts_at ?? $t->due_date ?? $t->completed_at)?->toDateString(),
                'project' => $t->project ? ['id' => $t->project->id, 'name' => $t->project->name] : null,
            ])->values(),
            'journals' => $a['journals']->map(fn ($j) => [
                'id' => $j->id, 'title' => $j->title, 'type' => ['value' => $j->type->value, 'label' => $j->type->label()],
                'date' => $j->date?->toDateString(),
                'project' => $j->project ? ['id' => $j->project->id, 'name' => $j->project->name] : null,
            ])->values(),
            'projects' => $a['projects']->map(fn ($p) => ['id' => $p->id, 'name' => $p->name])->values(),
        ]]);
    }

    public function storeActivity(Request $request, Intern $intern): JsonResponse
    {
        $this->allow($request, 'interns.update');
        $activity = $intern->activities()->make($this->activityData($request, $intern, true));
        $activity->created_by = $request->user()->id;
        $activity->save();

        return (new InternActivityResource($activity->load(['project:id,name', 'creator:id,firstname,lastname'])))->response()->setStatusCode(201);
    }

    public function updateActivity(Request $request, InternActivity $activity): InternActivityResource
    {
        $this->allow($request, 'interns.update');
        $activity->update($this->activityData($request, $activity->intern, false));

        return new InternActivityResource($activity->load(['project:id,name', 'creator:id,firstname,lastname']));
    }

    public function destroyActivity(Request $request, InternActivity $activity): JsonResponse
    {
        $this->allow($request, 'interns.update');
        $activity->delete();

        return response()->json(['message' => 'Activité supprimée.']);
    }

    /** GET /api/v1/interns/{id}/pdf — `type` : report (rapport de stage, par défaut) ou certificate (attestation). */
    public function pdf(Request $request, Intern $intern): Response
    {
        $this->allow($request, 'interns.view');
        $certificate = $request->input('type') === 'certificate';
        $pdf = $certificate ? QuotePdf::internCertificate($intern) : QuotePdf::internReport($intern);
        $name = ($certificate ? 'Attestation de stage — ' : 'Rapport de stage — ').$intern->fullName().'.pdf';

        return $request->boolean('inline') ? $pdf->stream($name) : $pdf->download($name);
    }

    private function validated(Request $request, bool $creating, ?Intern $intern = null): array
    {
        $req = $creating ? 'required' : 'sometimes';
        $data = $request->validate([
            'firstname' => [$req, 'string', 'max:255'],
            'lastname' => [$req, 'string', 'max:255'],
            'year' => ['sometimes', 'nullable', 'integer', 'min:2000', 'max:2100'],
            'start_date' => [$req, 'date'],
            'end_date' => [$req, 'date', 'after_or_equal:'.($request->input('start_date') ?? $intern?->start_date?->toDateString() ?? '1900-01-01')],
            'user_id' => ['sometimes', 'nullable', 'integer', Rule::exists('users', 'id')],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ], ['end_date.after_or_equal' => 'La fin du stage doit venir après son début.'], [
            'firstname' => 'prénom', 'lastname' => 'nom', 'year' => 'année', 'start_date' => 'début du stage', 'end_date' => 'fin du stage',
        ]);
        if (array_key_exists('year', $data) && $data['year'] === null) {
            unset($data['year']);
        }
        // Année du stage : celle du début, si elle n'est pas donnée
        if ($creating && empty($data['year'])) {
            $data['year'] = (int) substr((string) $data['start_date'], 0, 4);
        }

        return $data;
    }

    private function activityData(Request $request, Intern $intern, bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'date' => [$req, 'date', 'after_or_equal:'.$intern->start_date->toDateString(), 'before_or_equal:'.$intern->end_date->toDateString()],
            'title' => [$req, 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'project_id' => ['sometimes', 'nullable', 'integer', Rule::exists('projects', 'id')->whereNull('deleted_at')],
        ], [
            'date.after_or_equal' => 'La date doit être dans la période du stage.',
            'date.before_or_equal' => 'La date doit être dans la période du stage.',
        ], ['title' => 'intitulé']);
    }

    private function allow(Request $request, string $permission): void
    {
        abort_unless($request->user()->can($permission), 403, "Vous n'avez pas le droit de faire cette action.");
    }
}
