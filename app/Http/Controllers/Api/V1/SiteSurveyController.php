<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\SiteSurveyResource;
use App\Models\Article;
use App\Models\Client;
use App\Models\Contact;
use App\Models\QuoteLine;
use App\Models\SiteSurvey;
use App\Support\QuoteEditing;
use App\Support\SiteSurveyTree;
use App\Support\SyncQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Visites de chantier (`site_surveys.*`) : carte des besoins du client, saisie hors ligne (enregistrement par
 * `uuid`, la dernière version envoyée l'emporte), puis devis généré depuis la carte.
 */
class SiteSurveyController extends Controller
{
    private const RELATIONS = ['client:id,name', 'project:id,name', 'quote:id,number', 'creator:id,firstname,lastname'];

    /** GET /api/v1/site-surveys — `search`, `client_id` ; synchro : `updated_since`. */
    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();
        $this->allow($user->canAny(['site_surveys.view', 'site_surveys.view.own']));
        $query = SiteSurvey::query()->visibleTo($user)->with(self::RELATIONS)
            ->when($request->filled('client_id'), fn ($q) => $q->where('client_id', $request->integer('client_id')))
            ->when($request->filled('search'), function ($q) use ($request) {
                $like = '%'.$request->string('search').'%';
                $q->where(fn ($w) => $w->where('title', 'like', $like)->orWhere('address', 'like', $like)
                    ->orWhere('prospect', 'like', $like)
                    ->orWhereHas('client', fn ($c) => $c->where('name', 'like', $like)));
            })
            ->latest('updated_at')->orderByDesc('id');
        SyncQuery::apply($query, $request);

        return SiteSurveyResource::collection($query->paginate(SyncQuery::perPage($request, 50)))->additional(SyncQuery::meta());
    }

    public function show(Request $request, string $uuid): SiteSurveyResource
    {
        $survey = $this->find($uuid);
        $this->allow($survey->isVisibleTo($request->user()));

        return new SiteSurveyResource($survey->load(self::RELATIONS));
    }

    /**
     * PUT /api/v1/site-surveys/{uuid} — crée la visite si elle n'existe pas, sinon la remplace (carte entière).
     * Rejouable sans doublon : c'est ainsi que le téléphone et la tablette envoient leur travail hors ligne.
     */
    public function upsert(Request $request, string $uuid): JsonResponse
    {
        abort_unless(Str::isUuid($uuid), 404, 'Visite introuvable.');
        $user = $request->user();
        $survey = SiteSurvey::withTrashed()->where('uuid', $uuid)->first();
        if ($survey?->trashed()) {
            abort(410, 'Cette visite a été supprimée.');
        }
        if ($survey) {
            $this->allow($user->can('site_surveys.update') && $survey->isVisibleTo($user));
        } else {
            $this->allow($user->can('site_surveys.create'));
        }

        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'client_id' => ['nullable', 'integer', Rule::exists('clients', 'id')->whereNull('deleted_at')],
            'project_id' => ['nullable', 'integer', Rule::exists('projects', 'id')->whereNull('deleted_at')],
            'prospect' => ['nullable', 'array'],
            'prospect.name' => ['nullable', 'string', 'max:255'],
            'prospect.contact_name' => ['nullable', 'string', 'max:255'],
            'prospect.phone' => ['nullable', 'string', 'max:50'],
            'prospect.email' => ['nullable', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:500'],
            'visited_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:10000'],
            'nodes' => ['present', 'array', 'max:'.SiteSurveyTree::MAX_NODES],
            'nodes.*.id' => ['required', 'string', 'max:64'],
            'nodes.*.parent_id' => ['nullable', 'string', 'max:64'],
            'nodes.*.label' => ['nullable', 'string', 'max:255'],
            'nodes.*.notes' => ['nullable', 'string', 'max:2000'],
            'nodes.*.article_id' => ['nullable', 'integer'],
            'nodes.*.quantity' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'nodes.*.unit' => ['nullable', 'string', 'max:30'],
            'nodes.*.color' => ['nullable', 'string', 'max:20'],
            'nodes.*.position' => ['nullable', 'integer'],
        ], [], ['title' => 'titre', 'client_id' => 'client', 'project_id' => 'projet', 'nodes' => 'carte', 'nodes.*.quantity' => 'quantité']);

        $nodes = SiteSurveyTree::normalize($data['nodes']);
        // Article supprimé du stock entre-temps : le nœud garde son libellé, sans article
        $known = Article::query()->whereIn('id', array_filter(array_column($nodes, 'article_id')))->pluck('id')->flip();
        foreach ($nodes as &$n) {
            if ($n['article_id'] !== null && ! $known->has($n['article_id'])) {
                $n['article_id'] = null;
            }
        }
        unset($n);

        $survey ??= new SiteSurvey(['uuid' => $uuid]);
        $created = ! $survey->exists;
        $survey->fill([...$data, 'nodes' => $nodes, 'prospect' => array_filter($data['prospect'] ?? [], fn ($v) => $v !== null && $v !== '') ?: null]);
        if ($created) {
            $survey->created_by = $user->id;
            $survey->visited_at ??= today();
        }
        $survey->revision++;
        $survey->save();

        return (new SiteSurveyResource($survey->load(self::RELATIONS)))->response()->setStatusCode($created ? 201 : 200);
    }

    /** DELETE /api/v1/site-surveys/{uuid} — rejouable : déjà supprimée ou jamais envoyée, la réponse est la même. */
    public function destroy(Request $request, string $uuid): JsonResponse
    {
        $user = $request->user();
        $survey = SiteSurvey::where('uuid', $uuid)->first();
        if ($survey) {
            $this->allow($user->can('site_surveys.delete') || ($survey->created_by === $user->id && $user->can('site_surveys.update') && ! $survey->quote_id));
            $survey->delete();
        }

        return response()->json(['message' => 'Visite supprimée.']);
    }

    /**
     * POST /api/v1/site-surveys/{uuid}/quote — brouillon de devis depuis la carte : branches → sections, nœuds avec
     * article ou quantité → lignes (désignation, coût et coefficient de l'article ; sinon libellé à chiffrer).
     * Sans client, la fiche client (et son contact) est créée avec les informations du prospect.
     */
    public function quote(Request $request, string $uuid): JsonResponse
    {
        $user = $request->user();
        $survey = $this->find($uuid);
        $this->allow($survey->isVisibleTo($user) && $user->can('quotes.create'));
        // Demande rejouée par la file d'attente du téléphone : le devis déjà créé
        $clientUuid = $request->validate(['client_uuid' => ['nullable', 'uuid']])['client_uuid'] ?? null;
        if ($clientUuid && $existing = \App\Models\Quote::withTrashed()->where('client_uuid', $clientUuid)->first()) {
            return response()->json([
                'data' => new SiteSurveyResource($survey->load(self::RELATIONS)),
                'quote' => ['id' => $existing->id, 'number' => $existing->number],
                'message' => "Devis {$existing->number} déjà créé.",
            ]);
        }
        $sections = SiteSurveyTree::sections(SiteSurveyTree::normalize($survey->nodes ?? []));
        abort_if($sections === [], 422, 'Ajoutez au moins un article ou une quantité sur la carte pour générer le devis.');
        $prospect = $survey->prospect ?? [];
        if (! $survey->client_id) {
            abort_unless(filled($prospect['name'] ?? null) || filled($prospect['contact_name'] ?? null), 422, 'Choisissez un client ou renseignez le nom du prospect.');
            abort_unless($user->can('clients.create'), 403, "Vous ne pouvez pas créer de client : choisissez un client existant.");
        }

        $quote = DB::transaction(function () use ($survey, $sections, $prospect, $user, $clientUuid) {
            if (! $survey->client_id) {
                $survey->client_id = $this->createClient($prospect, $survey->address, $user->id)->id;
            }
            $quote = QuoteEditing::createDraft([
                'client_uuid' => $clientUuid,
                'client_id' => $survey->client_id,
                'project_id' => $survey->project_id,
                'title' => $survey->title,
                'notes' => trim('Devis issu de la visite de chantier du '.($survey->visited_at?->format('d/m/Y') ?? '').".\n".($survey->notes ?? '')),
            ], $user);
            $articles = Article::query()->whereIn('id', collect($sections)->flatMap(fn ($s) => array_column($s['lines'], 'article_id'))->filter())->get()->keyBy('id');

            foreach ($sections as $i => $s) {
                $section = $i === 0 ? tap($quote->sections()->first())->update(['title' => $s['title']]) : $quote->sections()->create(['title' => $s['title'], 'position' => $i]);
                foreach ($s['lines'] as $p => $n) {
                    $a = $n['article_id'] ? $articles->get($n['article_id']) : null;
                    $line = new QuoteLine([
                        'position' => $p,
                        'article_id' => $a?->id,
                        'designation' => $a?->designation ?? ($n['label'] !== '' ? $n['label'] : 'Sans titre'),
                        'reference' => $a?->reference,
                        'unit' => $n['unit'] ?? $a?->unit,
                        'category' => $a?->category ?? 'other',
                        'quantity' => $n['quantity'] ?? 1,
                        'unit_cost' => $a?->unit_cost ?? 0,
                        'coefficient' => $a?->coefficient ?? 1,
                        // Libellé de la carte gardé en commentaire quand il diffère de l'article
                        'comment' => trim(implode("\n", array_filter([$a && $n['label'] !== '' && $n['label'] !== $a->designation ? $n['label'] : null, $n['notes']]))) ?: null,
                    ]);
                    $section->lines()->save($line);
                }
            }
            $quote->recalculate();
            $survey->quote_id = $quote->id;
            $survey->save();

            return $quote;
        });

        return response()->json([
            'data' => new SiteSurveyResource($survey->refresh()->load(self::RELATIONS)),
            'quote' => ['id' => $quote->id, 'number' => $quote->number],
            'message' => "Devis {$quote->number} créé.",
        ], 201);
    }

    private function createClient(array $prospect, ?string $address, int $by): Client
    {
        $name = $prospect['name'] ?? $prospect['contact_name'];
        $client = new Client(['name' => $name, 'type' => filled($prospect['name'] ?? null) ? 'company' : 'individual', 'address' => $address]);
        $client->created_by = $by;
        $client->save();
        $client->syncPhonesAndEmails(
            filled($prospect['phone'] ?? null) ? [['number' => $prospect['phone']]] : null,
            filled($prospect['email'] ?? null) ? [['address' => $prospect['email']]] : null,
        );
        if (filled($prospect['contact_name'] ?? null) && filled($prospect['name'] ?? null)) {
            $parts = preg_split('/\s+/', trim($prospect['contact_name']), 2);
            $contact = new Contact([
                'client_id' => $client->id,
                'firstname' => $parts[0],
                'lastname' => $parts[1] ?? null,
                'phone' => $prospect['phone'] ?? null,
                'email' => $prospect['email'] ?? null,
            ]);
            $contact->created_by = $by;
            $contact->save();
        }

        return $client;
    }

    private function find(string $uuid): SiteSurvey
    {
        return SiteSurvey::where('uuid', $uuid)->firstOr(fn () => abort(404, 'Visite introuvable.'));
    }

    private function allow(bool $ok): void
    {
        abort_unless($ok, 403, "Vous n'avez pas le droit de faire cette action.");
    }
}
