<?php

declare(strict_types=1);

namespace App\Modules\Clients\Http\Controllers;

use App\Modules\Clients\Models\OfferPackage;
use App\Modules\Clients\Support\DevelopmentPlan;
use App\Modules\Clients\Support\StaffAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class DevelopmentPlanController
{
    public function index(DevelopmentPlan $plan): Response
    {
        $ws = StaffAccess::workspace();

        $counts = OfferPackage::query()
            ->whereHas('offer', fn ($q) => $q->withoutGlobalScopes()->where('workspace_id', $ws->id)->where('status', 'sent'))
            ->selectRaw('status, COUNT(*) as n, SUM(price_cents) as cents')
            ->groupBy('status')
            ->get()
            ->keyBy('status');

        return Inertia::render('offers/Plan', [
            'packages' => $plan->forWorkspace($ws),
            'summary' => [
                'pending' => (int) ($counts['pending']->n ?? 0),
                'accepted' => (int) ($counts['accepted']->n ?? 0),
                'rejected' => (int) ($counts['rejected']->n ?? 0),
                'accepted_cents' => (int) ($counts['accepted']->cents ?? 0),
                'pending_cents' => (int) ($counts['pending']->cents ?? 0),
            ],
        ]);
    }

    /** Reorder: the full list of accepted package ids in the wanted order. */
    public function reorder(Request $request): RedirectResponse
    {
        $ws = StaffAccess::workspace();
        StaffAccess::ensureCanManage($ws);
        $ids = array_map('intval', (array) $request->validate(['package_ids' => ['required', 'array'], 'package_ids.*' => ['integer']])['package_ids']);

        $owned = OfferPackage::query()->whereIn('id', $ids)
            ->whereHas('offer', fn ($q) => $q->withoutGlobalScopes()->where('workspace_id', $ws->id))
            ->pluck('id')->all();

        foreach ($ids as $i => $id) {
            if (in_array($id, $owned, true)) {
                OfferPackage::query()->whereKey($id)->update(['dev_priority' => $i + 1]);
            }
        }

        return back();
    }
}
