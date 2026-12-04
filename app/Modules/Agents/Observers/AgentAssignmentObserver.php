<?php

declare(strict_types=1);

namespace App\Modules\Agents\Observers;

use App\Models\User;
use App\Modules\Agents\Jobs\DeliverAgentWebhook;
use App\Modules\Agents\Support\AgentEvents;
use App\Modules\Issues\Models\IssueActivity;

/** Assigning an issue to an agent wakes it through its webhook. */
final class AgentAssignmentObserver
{
    public function created(IssueActivity $activity): void
    {
        if ($activity->kind !== 'assigned') {
            return;
        }
        $agentId = (int) (($activity->payload ?? [])['user_id'] ?? 0);
        $agent = $agentId > 0 ? User::query()->find($agentId) : null;
        if ($agent === null || ! $agent->isAgent() || $activity->actor_user_id === $agentId) {
            return;
        }

        $issue = $activity->issue()->with('team:id,key')->first();
        if ($issue === null) {
            return;
        }

        DeliverAgentWebhook::dispatch($agent->id, 'issue.assigned', AgentEvents::issuePayload($issue, $activity->actor_user_id))
            ->afterCommit();
    }
}
