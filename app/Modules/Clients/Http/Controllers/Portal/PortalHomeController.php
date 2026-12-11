<?php

declare(strict_types=1);

namespace App\Modules\Clients\Http\Controllers\Portal;

use App\Modules\Clients\Support\PortalScope;
use App\Modules\Issues\Support\WorkTree;
use App\Modules\Projects\Models\Project;
use Inertia\Inertia;
use Inertia\Response;

final class PortalHomeController
{
    public function __invoke(): Response
    {
        $client = PortalScope::client();
        $projects = PortalScope::projects()->orderBy('name')->get(['id', 'name', 'slug', 'color', 'icon', 'target_date']);

        $leaves = PortalScope::tree()->leaves()->groupBy('project_id');

        return Inertia::render('portal/Home', [
            'client' => ['name' => $client->displayName()],
            'projects' => $projects->map(fn (Project $p): array => [
                'slug' => $p->slug,
                'name' => $p->name,
                'color' => $p->color,
                'icon' => $p->icon,
                'target_date' => $p->target_date?->toDateString(),
                'progress' => WorkTree::progress($leaves->get($p->id) ?? collect()),
            ]),
        ]);
    }
}
