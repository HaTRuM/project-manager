<?php

declare(strict_types=1);

namespace App\Modules\Clients\Http\Controllers;

use App\Modules\Clients\Models\Offer;
use App\Modules\Clients\Models\OfferPackage;
use App\Modules\Clients\Support\OfferEditor;
use App\Modules\Clients\Support\PackageRules;
use App\Modules\Clients\Support\StaffAccess;
use App\Modules\Clients\Support\Toast;
use App\Modules\Cycles\Models\Cycle;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class OfferPackageController
{
    public function __construct(private readonly OfferEditor $editor) {}

    public function store(Request $request, int $offer): RedirectResponse
    {
        $this->editor->addPackage($this->draft($offer), $this->validated($request));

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

        $this->editor->setIssues($p, $ids);

        return back();
    }

    /** Shortcut: add the sprint's tasks that belong to this client. */
    public function sprint(Request $request, int $offer, int $package): RedirectResponse
    {
        $o = $this->draft($offer);
        $p = $this->package($o, $package);
        $cycleId = (int) $request->validate(['cycle_id' => ['required', 'integer']])['cycle_id'];

        $cycle = Cycle::query()->whereHas('team', fn ($q) => $q->withoutGlobalScopes()->where('workspace_id', $o->workspace_id))->findOrFail($cycleId);

        $added = $this->editor->addSprintIssues($p, $cycle);

        Toast::success($added.' tareas añadidas desde '.$cycle->name.'.');

        return back();
    }

    public function dependencies(Request $request, int $offer, int $package): RedirectResponse
    {
        $p = $this->package($this->draft($offer), $package);
        $ids = array_map('intval', (array) $request->validate([
            'package_ids' => ['present', 'array'],
            'package_ids.*' => ['integer'],
        ])['package_ids']);

        $this->editor->setDependencies($p, $ids);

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
        return OfferEditor::packageAttributes(
            $request->validate(OfferEditor::packageRules(), [], OfferEditor::attributeNames()),
        );
    }
}
