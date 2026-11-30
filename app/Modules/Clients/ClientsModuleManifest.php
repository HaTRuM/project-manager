<?php

declare(strict_types=1);

namespace App\Modules\Clients;

use App\Core\Contracts\ModuleManifest;

final class ClientsModuleManifest implements ModuleManifest
{
    public function slug(): string
    {
        return 'clients';
    }

    public function label(): string
    {
        return 'Clients';
    }

    public function description(): string
    {
        return 'Clients (people or companies) that own projects, sign in to a read-only portal, comment on their backlog and receive offers.';
    }

    public function icon(): string
    {
        return 'briefcase';
    }

    public function isMandatory(): bool
    {
        return false;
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
        return ['workspaces', 'projects', 'issues'];
    }
}
