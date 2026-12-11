<?php

declare(strict_types=1);

namespace App\Modules\Clients\Http\Controllers;

use App\Modules\Clients\Models\Client;
use App\Modules\Clients\Models\Offer;
use App\Modules\Clients\Models\OfferPackage;
use App\Modules\Clients\Support\Deck\Decks;
use App\Modules\Clients\Support\OfferEditor;
use App\Modules\Clients\Support\OfferSender;
use App\Modules\Clients\Support\PackageContents;
use App\Modules\Clients\Support\PackageCoverage;
use App\Modules\Clients\Support\PackageRules;
use App\Modules\Clients\Support\StaffAccess;
use App\Modules\Clients\Support\Toast;
use App\Modules\Cycles\Models\Cycle;
use App\Modules\Issues\Models\Issue;
use App\Modules\Issues\Support\IssueFamily;
use App\Modules\Issues\Support\WorkTree;
use App\Modules\Projects\Models\Project;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class OfferController
{
    public function index(): Response
    {
        $ws = StaffAccess::workspace();

        $offers = Offer::query()->withoutGlobalScopes()
            ->where('workspace_id', $ws->id)
            ->with(['client' => fn ($q) => $q->withoutGlobalScopes(), 'packages:id,offer_id,price_cents,status'])
            ->orderByDesc('number')
            ->get()
            ->map(fn (Offer $o): array => [
                'id' => $o->id,
                'number' => $o->number,
                'title' => $o->title,
                'client' => $o->client?->displayName(),
                'status' => $o->status,
                'sent_at' => $o->sent_at?->toIso8601String(),
                'subtotal_cents' => (int) $o->packages->sum('price_cents'),
                'accepted_cents' => (int) $o->packages->where('status', OfferPackage::ACCEPTED)->sum('price_cents'),
                'counts' => [
                    'pending' => $o->packages->where('status', OfferPackage::PENDING)->count(),
                    'accepted' => $o->packages->where('status', OfferPackage::ACCEPTED)->count(),
                    'rejected' => $o->packages->where('status', OfferPackage::REJECTED)->count(),
                ],
            ]);

        return Inertia::render('offers/Index', [
            'offers' => $offers,
            'clients' => Client::query()->withoutGlobalScopes()->where('workspace_id', $ws->id)->whereNull('archived_at')->get()
                ->map(fn (Client $c) => ['id' => $c->id, 'name' => $c->displayName()])->sortBy('name')->values(),
        ]);
    }

    public function store(Request $request, OfferEditor $editor): RedirectResponse
    {
        $ws = StaffAccess::workspace();
        StaffAccess::ensureCanManage($ws);

        $data = $request->validate(
            OfferEditor::createRules($ws, $request->integer('client_id')), [], OfferEditor::attributeNames(),
        );

        $offer = $editor->create($ws, $data, auth()->id());

        return redirect('/offers/'.$offer->id);
    }

    public function show(int $offer): Response
    {
        $ws = StaffAccess::workspace();
        $o = self::find($ws, $offer);
        $o->load(['packages.issues.workflowState', 'packages.issues.team', 'packages.dependencies', 'client' => fn ($q) => $q->withoutGlobalScopes()]);

        $subtotal = (int) $o->packages->sum('price_cents');
        $vat = (int) $o->packages->sum(fn (OfferPackage $p) => $p->vatCents($o->vat_rate));

        // Tasks of the client's projects that can still go into a package.
        $projectIds = Project::query()->withoutGlobalScopes()->where('workspace_id', $ws->id)->where('client_id', $o->client_id)->pluck('id');
        // Taken by a package, or inside or above something that is.
        $attached = array_keys(PackageCoverage::attachedElsewhere(null, (int) $o->client_id));
        $taken = array_flip([...$attached, ...array_keys(IssueFamily::below($attached)), ...collect($attached)->flatMap(fn (int $id) => IssueFamily::above($id))->all()]);
        $tree = new WorkTree(WorkTree::presentable(Issue::query()->withoutGlobalScopes())
            ->whereIn('project_id', $projectIds)
            ->with([...WorkTree::relations(), 'project:id,name'])
            ->orderBy('project_id')->orderBy('number')->get());
        $candidates = $tree->all()->map(fn (Issue $i) => [
            'id' => $i->id,
            'identifier' => $i->identifier(),
            'title' => $i->title,
            'project' => $i->project?->name,
            'state' => $i->workflowState ? ['type' => $i->workflowState->type, 'color' => $i->workflowState->color] : null,
            'taken' => isset($taken[$i->id]),
            'kind' => $tree->isTask($i) ? 'task' : 'story',
            'tasks' => $tree->isTask($i) ? 0 : $tree->leaves($i)->reject(fn (Issue $l) => $l->id === $i->id)->count(),
        ]);
        $contents = new PackageContents($o);

        $otherPackages = OfferPackage::query()
            ->whereHas('offer', fn ($q) => $q->withoutGlobalScopes()->where('workspace_id', $ws->id)->where('client_id', $o->client_id))
            ->with(['offer' => fn ($q) => $q->withoutGlobalScopes()])
            ->get()
            ->map(fn (OfferPackage $p) => ['id' => $p->id, 'title' => $p->title, 'offer' => $p->offer->number, 'status' => $p->status]);

        return Inertia::render('offers/Show', [
            'offer' => [
                'id' => $o->id,
                'number' => $o->number,
                'title' => $o->title,
                'intro' => $o->intro,
                'status' => $o->status,
                'vat_rate' => $o->vat_rate,
                'valid_until' => $o->valid_until?->toDateString(),
                'sent_at' => $o->sent_at?->toIso8601String(),
                'client' => ['id' => $o->client_id, 'name' => $o->client?->displayName()],
                'packages' => $o->packages->map(fn (OfferPackage $p) => [
                    'id' => $p->id,
                    'title' => $p->title,
                    'description' => $p->description,
                    'price_cents' => $p->price_cents,
                    'lead_time_days' => $p->lead_time_days,
                    'status' => $p->status,
                    'decided_at' => $p->decided_at?->toIso8601String(),
                    'depends_on' => $p->dependencies->pluck('id')->values()->all(),
                    ...$contents->forTeam($p),
                    'issues' => $p->issues->map(fn (Issue $i) => [
                        'id' => $i->id,
                        'identifier' => $i->identifier(),
                        'title' => $i->title,
                        'state' => $i->workflowState ? ['type' => $i->workflowState->type, 'color' => $i->workflowState->color, 'name' => $i->workflowState->name] : null,
                    ])->values(),
                ])->values(),
                'totals' => ['subtotal_cents' => $subtotal, 'vat_cents' => $vat, 'total_cents' => $subtotal + $vat],
            ],
            'deck' => Decks::present($o),
            'candidates' => $candidates,
            'client_packages' => $otherPackages,
            'cycles' => Cycle::query()->whereIn('team_id', Issue::query()->withoutGlobalScopes()->whereIn('project_id', $projectIds)->select('team_id'))
                ->orderByDesc('starts_at')->limit(20)->get(['id', 'name', 'number', 'starts_at']),
            'can_manage' => in_array(StaffAccess::role($ws), ['owner', 'admin', 'member'], true),
        ]);
    }

    public function update(Request $request, int $offer): RedirectResponse
    {
        $ws = StaffAccess::workspace();
        $o = self::find($ws, $offer);
        StaffAccess::ensureCanManage($ws);
        PackageRules::ensureDraft($o);

        $o->update($request->validate(OfferEditor::updateRules(), [], OfferEditor::attributeNames()));

        return back();
    }

    public function send(int $offer, OfferSender $sender): RedirectResponse
    {
        $ws = StaffAccess::workspace();
        $o = self::find($ws, $offer);
        StaffAccess::ensureCanManage($ws);
        PackageRules::ensureDraft($o);

        if ($sender->send($o) === 0) {
            Toast::warning("Oferta {$o->number} enviada, pero el cliente no tiene a nadie con acceso al portal. Invita a un contacto desde su ficha.");
        } else {
            Toast::success("Oferta {$o->number} enviada al cliente.");
        }

        return back();
    }

    public static function find(Workspace $ws, int $id): Offer
    {
        return Offer::query()->withoutGlobalScopes()->where('workspace_id', $ws->id)->findOrFail($id);
    }
}
