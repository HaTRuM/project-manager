<?php

declare(strict_types=1);

namespace App\Modules\Clients\Http\Controllers;

use App\Modules\Clients\Models\Client;
use App\Modules\Clients\Models\Offer;
use App\Modules\Clients\Models\OfferPackage;
use App\Modules\Clients\Support\OfferNumberer;
use App\Modules\Clients\Support\OfferSender;
use App\Modules\Clients\Support\PackageRules;
use App\Modules\Clients\Support\StaffAccess;
use App\Modules\Clients\Support\Toast;
use App\Modules\Cycles\Models\Cycle;
use App\Modules\Issues\Models\Issue;
use App\Modules\Projects\Models\Project;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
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

    public function store(Request $request): RedirectResponse
    {
        $ws = StaffAccess::workspace();
        StaffAccess::ensureCanManage($ws);

        $data = $request->validate([
            'client_id' => ['required', 'integer', Rule::exists('clients', 'id')->where('workspace_id', $ws->id)],
            'project_id' => ['nullable', 'integer', Rule::exists('projects', 'id')->where('workspace_id', $ws->id)->where('client_id', $request->integer('client_id'))],
            'title' => ['required', 'string', 'max:200'],
            'intro' => ['nullable', 'string', 'max:20000'],
            'vat_rate' => ['nullable', 'integer', 'min:0', 'max:100'],
            'valid_until' => ['nullable', 'date'],
        ], [], ['client_id' => 'cliente', 'project_id' => 'proyecto', 'title' => 'título']);

        $offer = DB::transaction(fn () => Offer::query()->create([
            'workspace_id' => $ws->id,
            'number' => OfferNumberer::next($ws),
            'vat_rate' => $data['vat_rate'] ?? 21,
            'created_by_user_id' => auth()->id(),
        ] + collect($data)->except('vat_rate')->all()));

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
        $taken = DB::table('offer_package_issue')
            ->join('offer_packages', 'offer_packages.id', '=', 'offer_package_issue.offer_package_id')
            ->where('offer_packages.status', '!=', OfferPackage::REJECTED)
            ->pluck('offer_package_issue.issue_id', 'offer_package_issue.issue_id');
        $candidates = Issue::query()->withoutGlobalScopes()
            ->whereIn('project_id', $projectIds)->whereNull('deleted_at')->whereNull('archived_at')
            ->with(['team', 'workflowState', 'project:id,name'])
            ->orderBy('project_id')->orderBy('number')
            ->get()
            ->map(fn (Issue $i) => [
                'id' => $i->id,
                'identifier' => $i->identifier(),
                'title' => $i->title,
                'project' => $i->project?->name,
                'state' => $i->workflowState ? ['type' => $i->workflowState->type, 'color' => $i->workflowState->color] : null,
                'taken' => $taken->has($i->id),
            ]);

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
                    'issues' => $p->issues->map(fn (Issue $i) => [
                        'id' => $i->id,
                        'identifier' => $i->identifier(),
                        'title' => $i->title,
                        'state' => $i->workflowState ? ['type' => $i->workflowState->type, 'color' => $i->workflowState->color, 'name' => $i->workflowState->name] : null,
                    ])->values(),
                ])->values(),
                'totals' => ['subtotal_cents' => $subtotal, 'vat_cents' => $vat, 'total_cents' => $subtotal + $vat],
            ],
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

        $o->update($request->validate([
            'title' => ['required', 'string', 'max:200'],
            'intro' => ['nullable', 'string', 'max:20000'],
            'vat_rate' => ['required', 'integer', 'min:0', 'max:100'],
            'valid_until' => ['nullable', 'date'],
        ], [], ['title' => 'título', 'vat_rate' => 'IVA', 'valid_until' => 'validez']));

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
