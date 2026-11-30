<?php

declare(strict_types=1);

namespace App\Modules\Clients\Http\Controllers;

use App\Modules\Clients\Models\Offer;
use App\Modules\Clients\Models\OfferPackage;
use App\Modules\Clients\Support\Money;
use App\Modules\Clients\Support\PackageRules;
use App\Modules\Clients\Support\StaffAccess;
use App\Modules\Clients\Support\Toast;
use App\Modules\Cycles\Models\Cycle;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class OfferPackageController
{
    public function store(Request $request, int $offer): RedirectResponse
    {
        $o = $this->draft($offer);

        $o->packages()->create($this->validated($request) + [
            'position' => (int) $o->packages()->max('position') + 1,
        ]);

        return back();
    }

    public function update(Request $request, int $offer, int $package): RedirectResponse
    {
        $p = $this->package($this->draft($offer), $package);
        $p->update($this->validated($request));

        return back();
    }

    public function destroy(int $offer, int $package): RedirectResponse
    {
        $this->package($this->draft($offer), $package)->delete();

        return back();
    }

    public function issues(Request $request, int $offer, int $package): RedirectResponse
    {
        $p = $this->package($this->draft($offer), $package);
        $ids = array_map('intval', (array) $request->validate([
            'issue_ids' => ['present', 'array'],
            'issue_ids.*' => ['integer'],
        ])['issue_ids']);

        PackageRules::ensureIssuesAvailable($p, $ids);
        $p->issues()->sync($ids);

        return back();
    }

    /** Shortcut: add the sprint's tasks that belong to this client. */
    public function sprint(Request $request, int $offer, int $package): RedirectResponse
    {
        $o = $this->draft($offer);
        $p = $this->package($o, $package);
        $cycleId = (int) $request->validate(['cycle_id' => ['required', 'integer']])['cycle_id'];

        $cycle = Cycle::query()->whereHas('team', fn ($q) => $q->withoutGlobalScopes()->where('workspace_id', $o->workspace_id))->findOrFail($cycleId);

        $ids = DB::table('issues')
            ->join('projects', 'projects.id', '=', 'issues.project_id')
            ->where('issues.cycle_id', $cycle->id)
            ->where('projects.client_id', $o->client_id)
            ->whereNull('issues.deleted_at')
            ->whereNotIn('issues.id', DB::table('offer_package_issue')
                ->join('offer_packages', 'offer_packages.id', '=', 'offer_package_issue.offer_package_id')
                ->where('offer_packages.status', '!=', OfferPackage::REJECTED)
                ->where('offer_packages.id', '!=', $p->id)
                ->select('offer_package_issue.issue_id'))
            ->pluck('issues.id')->map(fn ($v) => (int) $v)->all();

        $p->issues()->syncWithoutDetaching($ids);

        Toast::success(count($ids).' tareas añadidas desde '.$cycle->name.'.');

        return back();
    }

    public function dependencies(Request $request, int $offer, int $package): RedirectResponse
    {
        $p = $this->package($this->draft($offer), $package);
        $ids = array_map('intval', (array) $request->validate([
            'package_ids' => ['present', 'array'],
            'package_ids.*' => ['integer'],
        ])['package_ids']);

        PackageRules::ensureValidDependencies($p, $ids);
        $p->dependencies()->sync($ids);

        return back();
    }

    private function draft(int $offer): Offer
    {
        $ws = StaffAccess::workspace();
        $o = OfferController::find($ws, $offer);
        StaffAccess::ensureCanManage($ws);
        PackageRules::ensureDraft($o);

        return $o;
    }

    private function package(Offer $offer, int $id): OfferPackage
    {
        return $offer->packages()->findOrFail($id);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:20000'],
            'price' => ['required'],
            'lead_time_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
        ], [], ['title' => 'título', 'price' => 'precio', 'lead_time_days' => 'plazo']);

        $cents = Money::parseEuros($data['price']);
        if ($cents === null) {
            throw ValidationException::withMessages(['price' => 'Escribe el precio en euros, por ejemplo 1.250,00.']);
        }

        return [
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'price_cents' => $cents,
            'lead_time_days' => $data['lead_time_days'] ?? null,
        ];
    }
}
