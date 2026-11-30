<?php

declare(strict_types=1);

namespace App\Modules\Clients\Http\Controllers\Portal;

use App\Modules\Clients\Support\PortalScope;
use App\Modules\Projects\Models\Project;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class PortalHomeController
{
    public function __invoke(): Response
    {
        $client = PortalScope::client();
        $projects = PortalScope::projects()->orderBy('name')->get(['id', 'name', 'slug', 'color', 'icon', 'target_date']);

        // Progress per project: completed / total (canceled excluded).
        $counts = PortalScope::issues()
            ->join('workflow_states', 'workflow_states.id', '=', 'issues.workflow_state_id')
            ->where('workflow_states.type', '!=', 'canceled')
            ->groupBy('issues.project_id')
            ->get([
                'issues.project_id',
                DB::raw('COUNT(*) as total'),
                DB::raw("SUM(CASE WHEN workflow_states.type = 'completed' THEN 1 ELSE 0 END) as completed"),
            ])
            ->keyBy('project_id');

        return Inertia::render('portal/Home', [
            'client' => ['name' => $client->displayName()],
            'projects' => $projects->map(fn (Project $p): array => [
                'slug' => $p->slug,
                'name' => $p->name,
                'color' => $p->color,
                'icon' => $p->icon,
                'target_date' => $p->target_date?->toDateString(),
                'progress' => [
                    'total' => (int) ($counts[$p->id]->total ?? 0),
                    'completed' => (int) ($counts[$p->id]->completed ?? 0),
                ],
            ]),
        ]);
    }
}
