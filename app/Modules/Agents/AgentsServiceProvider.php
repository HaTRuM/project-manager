<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Core\Registries\ModuleRegistry;
use App\Core\Support\ModuleServiceProvider;
use App\Modules\Agents\Observers\AgentAssignmentObserver;
use App\Modules\Agents\Observers\AgentReplyObserver;
use App\Modules\Issues\Models\Comment;
use App\Modules\Issues\Models\IssueActivity;

final class AgentsServiceProvider extends ModuleServiceProvider
{
    public function slug(): string
    {
        return 'agents';
    }

    public function boot(): void
    {
        parent::boot();

        $this->app->make(ModuleRegistry::class)->register(new AgentsModuleManifest);

        IssueActivity::observe(AgentAssignmentObserver::class);
        Comment::observe(AgentReplyObserver::class);
    }
}
