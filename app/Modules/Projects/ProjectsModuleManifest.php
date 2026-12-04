<?php

declare(strict_types=1);

namespace App\Modules\Projects;

use App\Core\Contracts\ModuleManifest;
use App\Core\Contracts\ProvidesMcpTools;
use App\Modules\Projects\Mcp\Tools\BacklogReorder;
use App\Modules\Projects\Mcp\Tools\MilestonesUpdate;
use App\Modules\Projects\Mcp\Tools\ProjectsAddMilestone;
use App\Modules\Projects\Mcp\Tools\ProjectsCreate;
use App\Modules\Projects\Mcp\Tools\ProjectsDelete;
use App\Modules\Projects\Mcp\Tools\ProjectsGet;
use App\Modules\Projects\Mcp\Tools\ProjectsLabels;
use App\Modules\Projects\Mcp\Tools\ProjectsList;
use App\Modules\Projects\Mcp\Tools\ProjectsMembers;
use App\Modules\Projects\Mcp\Tools\ProjectsResources;
use App\Modules\Projects\Mcp\Tools\ProjectsRestore;
use App\Modules\Projects\Mcp\Tools\ProjectsTrash;
use App\Modules\Projects\Mcp\Tools\ProjectsUpdate;

final class ProjectsModuleManifest implements ModuleManifest, ProvidesMcpTools
{
    public function slug(): string
    {
        return 'projects';
    }

    public function label(): string
    {
        return 'Projects';
    }

    public function description(): string
    {
        return 'Cross-team initiatives with milestones, leads and target dates.';
    }

    public function icon(): string
    {
        return 'folder-kanban';
    }

    public function isMandatory(): bool
    {
        return false;
    }

    public function defaultLimits(): array
    {
        return [
            'max_active_projects_per_workspace' => 200,
        ];
    }

    public function onboardingSteps(): array
    {
        return [];
    }

    public function dependencies(): array
    {
        return ['workspaces', 'teams'];
    }

    public function mcpTools(): array
    {
        return [
            ProjectsList::class,
            ProjectsGet::class,
            ProjectsCreate::class,
            ProjectsUpdate::class,
            ProjectsAddMilestone::class,
            MilestonesUpdate::class,
            ProjectsMembers::class,
            ProjectsLabels::class,
            ProjectsResources::class,
            BacklogReorder::class,
            ProjectsTrash::class,
            ProjectsRestore::class,
            ProjectsDelete::class,
        ];
    }
}
