<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Core\Contracts\ModuleManifest;
use App\Core\Contracts\ProvidesMcpTools;
use App\Modules\Agents\Mcp\Tools\AgentsList;
use App\Modules\Agents\Mcp\Tools\AgentsQueueOrder;
use App\Modules\Agents\Mcp\Tools\IssuesAsk;
use App\Modules\Agents\Mcp\Tools\IssuesHandoff;
use App\Modules\Agents\Mcp\Tools\IssuesNext;

final class AgentsModuleManifest implements ModuleManifest, ProvidesMcpTools
{
    public function slug(): string
    {
        return 'agents';
    }

    public function label(): string
    {
        return 'Agentes';
    }

    public function description(): string
    {
        return 'AI agents as teammates: their own identity and token, a work queue (issues-next), questions that wait for a human (issues-ask) and signed webhooks.';
    }

    public function icon(): string
    {
        return 'bot';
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
            AgentsList::class,
            IssuesNext::class,
            IssuesAsk::class,
            IssuesHandoff::class,
            AgentsQueueOrder::class,
        ];
    }
}
