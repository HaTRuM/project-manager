<?php

declare(strict_types=1);

namespace App\Modules\Changes;

use App\Core\Contracts\ModuleManifest;
use App\Core\Contracts\ProvidesMcpTools;
use App\Modules\Changes\Mcp\Tools\ChangesMap;
use App\Modules\Changes\Mcp\Tools\IssuesChanges;

final class ChangesModuleManifest implements ModuleManifest, ProvidesMcpTools
{
    public function slug(): string
    {
        return 'changes';
    }

    public function label(): string
    {
        return 'Mapa de cambios';
    }

    public function description(): string
    {
        return 'What each pull request touched, by module: what a delivery changed, which tests it touched, collisions between open branches and where the code is moving. Fed by GitHub, no manual work.';
    }

    public function icon(): string
    {
        return 'waypoints';
    }

    public function isMandatory(): bool
    {
        return true;
    }

    public function defaultLimits(): array
    {
        return [];
    }

    public function onboardingSteps(): array
    {
        return [];
    }

    public function dependencies(): array
    {
        return ['workspaces', 'issues'];
    }

    public function mcpTools(): array
    {
        return [
            IssuesChanges::class,
            ChangesMap::class,
        ];
    }
}
