<?php

declare(strict_types=1);

namespace App\Modules\Agents\Support;

use App\Models\User;
use App\Modules\Issues\Models\Issue;
use App\Modules\Issues\Models\IssueRelation;
use App\Modules\Issues\Support\IssueStarter;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * An assignee's work queue. Used by issues-next (the agent asks for work),
 * agents-list and the /agents screen, so all three agree on what "queued",
 * "working" and "waiting for you" mean.
 */
final class AgentQueue
{
    /** Issues assigned to $userId that are open, not archived. */
    public function base(Workspace $workspace, int $userId): Builder
    {
        return Issue::query()
            ->where('workspace_id', $workspace->id)
            ->where('assignee_user_id', $userId)
            ->whereNull('archived_at')
            ->whereHas('workflowState', fn ($q) => $q->whereNotIn('type', ['completed', 'canceled']));
    }

    /** @return Collection<int, Issue> started, not waiting for a human */
    public function working(Workspace $workspace, int $userId): Collection
    {
        return $this->base($workspace, $userId)
            ->whereHas('workflowState', fn ($q) => $q->where('type', 'started'))
            ->whereNull('waiting_reply_since')
            ->whereNull('in_review_since')
            ->with(['team:id,key,color', 'workflowState'])
            ->orderByRaw('CASE WHEN priority = 0 THEN 9 ELSE priority END')
            ->orderBy('started_at')
            ->get();
    }

    /** @return Collection<int, Issue> */
    public function waiting(Workspace $workspace, int $userId): Collection
    {
        return $this->base($workspace, $userId)
            ->whereNotNull('waiting_reply_since')
            ->with(['team:id,key,color', 'workflowState'])
            ->orderBy('waiting_reply_since')
            ->get();
    }

    /** @return Collection<int, Issue> handed in, waiting for a human review */
    public function inReview(Workspace $workspace, int $userId): Collection
    {
        return $this->base($workspace, $userId)
            ->whereNotNull('in_review_since')
            ->with(['team:id,key,color', 'workflowState'])
            ->orderBy('in_review_since')
            ->get();
    }

    /** @return Collection<int, Issue> not started yet, in pick-up order */
    public function queued(Workspace $workspace, int $userId): Collection
    {
        return $this->base($workspace, $userId)
            ->whereHas('workflowState', fn ($q) => $q->whereIn('type', IssueStarter::STARTABLE))
            ->whereNull('waiting_reply_since')
            ->whereNull('in_review_since')
            // An intent being tried as variants is worked through them.
            ->whereDoesntHave('children', fn ($q) => $q->whereNotNull('variant_label'))
            ->with(['team:id,key,color', 'workflowState'])
            ->orderByRaw('CASE WHEN priority = 0 THEN 9 ELSE priority END')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    /** Open issues that block this one (relation "blocks" towards it, blocker not done). */
    public function openBlockers(Issue $issue): Collection
    {
        return Issue::query()
            ->whereIn('id', IssueRelation::query()
                ->where('target_issue_id', $issue->id)
                ->where('type', 'blocks')
                ->select('source_issue_id'))
            ->whereHas('workflowState', fn ($q) => $q->whereNotIn('type', ['completed', 'canceled']))
            ->with('team:id,key')
            ->get();
    }

    /**
     * Claims the next ready issue for $user: skips blocked ones and those a
     * package gate holds back; a lost race moves on to the next candidate.
     *
     * @return array{issue: ?Issue, skipped: list<string>}
     */
    public function claimNext(Workspace $workspace, User $user, callable $branchFor): array
    {
        $skipped = [];
        foreach ($this->queued($workspace, (int) $user->getKey())->take(25) as $issue) {
            $blockers = $this->openBlockers($issue);
            if ($blockers->isNotEmpty()) {
                $skipped[] = $issue->identifier().' (bloqueada por '.$blockers->map->identifier()->implode(', ').')';

                continue;
            }

            $result = app(IssueStarter::class)->start($issue, $user, $branchFor($issue));
            if (isset($result['error'])) {
                $skipped[] = $issue->identifier().' ('.$result['error'].')';

                continue;
            }
            if ($result['lost'] ?? false) {
                continue;
            }

            return ['issue' => $issue->fresh(), 'skipped' => $skipped];
        }

        return ['issue' => null, 'skipped' => $skipped];
    }
}
