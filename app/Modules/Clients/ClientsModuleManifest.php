<?php

declare(strict_types=1);

namespace App\Modules\Clients;

use App\Core\Contracts\ModuleManifest;
use App\Core\Contracts\ProvidesMcpTools;
use App\Modules\Clients\Mcp\Tools\Briefing;
use App\Modules\Clients\Mcp\Tools\ClientsCreate;
use App\Modules\Clients\Mcp\Tools\ClientsInvite;
use App\Modules\Clients\Mcp\Tools\ClientsList;
use App\Modules\Clients\Mcp\Tools\ClientsRevokeContact;
use App\Modules\Clients\Mcp\Tools\ClientsUpdate;
use App\Modules\Clients\Mcp\Tools\OffersCreate;
use App\Modules\Clients\Mcp\Tools\OffersDeckGet;
use App\Modules\Clients\Mcp\Tools\OffersDeckSave;
use App\Modules\Clients\Mcp\Tools\OffersGet;
use App\Modules\Clients\Mcp\Tools\OffersList;
use App\Modules\Clients\Mcp\Tools\OffersPackagesAdd;
use App\Modules\Clients\Mcp\Tools\OffersPackagesAddSprint;
use App\Modules\Clients\Mcp\Tools\OffersPackagesRemove;
use App\Modules\Clients\Mcp\Tools\OffersPackagesUpdate;
use App\Modules\Clients\Mcp\Tools\OffersSend;
use App\Modules\Clients\Mcp\Tools\OffersUpdate;
use App\Modules\Clients\Mcp\Tools\PlanGet;
use App\Modules\Clients\Mcp\Tools\PlanReorder;

final class ClientsModuleManifest implements ModuleManifest, ProvidesMcpTools
{
    public function mcpTools(): array
    {
        return [
            Briefing::class,
            ClientsList::class,
            ClientsCreate::class,
            ClientsUpdate::class,
            ClientsInvite::class,
            ClientsRevokeContact::class,
            OffersList::class,
            OffersGet::class,
            OffersCreate::class,
            OffersUpdate::class,
            OffersPackagesAdd::class,
            OffersPackagesUpdate::class,
            OffersPackagesRemove::class,
            OffersPackagesAddSprint::class,
            OffersSend::class,
            OffersDeckGet::class,
            OffersDeckSave::class,
            PlanGet::class,
            PlanReorder::class,
        ];
    }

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
