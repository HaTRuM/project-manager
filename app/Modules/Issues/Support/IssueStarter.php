<?php

declare(strict_types=1);

namespace App\Modules\Issues\Support;

use App\Models\User;
use App\Modules\Clients\Support\PackageGate;
use App\Modules\Issues\Models\Issue;
use App\Modules\Teams\Models\WorkflowState;
use Illuminate\Support\Facades\DB;

/**
 * Starting work on an issue, shared by issues-start and issues-next so both
 * apply the same rules (package gate, archived) and record the same history.
 *
 * The move to the started state is a compare-and-set on the issue's current
 * state: when two callers race for the same issue only one wins, the other
 * gets `lost`.
 */
final class IssueStarter
{
    public const STARTABLE = ['triage', 'backlog', 'unstarted'];

    /**
     * @return array{changed: bool, lost?: bool, error?: string}
     */
    public function start(Issue $issue, User $user, string $branch): array
    {
        $issue->loadMissing(['team:id,key', 'workflowState']);

        if ($issue->archived_at !== null) {
            return ['changed' => false, 'error' => $issue->identifier().' is archived. Unarchive it before starting work.'];
        }

        $startable = in_array($issue->workflowState?->type, self::STARTABLE, true);
        $started = null;
        if ($startable) {
            $started = WorkflowState::query()
                ->where('team_id', $issue->team_id)
                ->where('type', 'started')
                ->orderBy('position')
                ->first();
            if ($started === null) {
                return ['changed' => false, 'error' => "Team '{$issue->team?->key}' has no started state."];
            }
        }

        $blocked = PackageGate::blockReason($issue, entersSprint: false, starts: $started !== null);
        if ($blocked !== null) {
            return ['changed' => false, 'error' => $blocked];
        }

        return DB::transaction(function () use ($issue, $started, $user, $branch): array {
            if (trim((string) $issue->git_branch_name) === '') {
                Issue::query()->whereKey($issue->id)->update(['git_branch_name' => $branch]);
                $issue->git_branch_name = $branch;
            }

            if ($started === null) {
                return ['changed' => false];
            }

            $recorder = app(IssueActivityRecorder::class);
            $snapshot = $recorder->snapshot($issue);

            // Compare-and-set: only if nobody moved it since we read it.
            $won = Issue::query()
                ->whereKey($issue->id)
                ->where('workflow_state_id', $issue->workflow_state_id)
                ->update([
                    'workflow_state_id' => $started->id,
                    'assignee_user_id' => $user->getAuthIdentifier(),
                    'started_at' => $issue->started_at ?? now(),
                    'updated_at' => now(),
                ]);
            if ($won !== 1) {
                return ['changed' => false, 'lost' => true];
            }

            $recorder->record(
                $issue->fresh(['labels']),
                $snapshot['before'],
                $snapshot['labelIds'],
                (int) $user->getAuthIdentifier(),
            );

            return ['changed' => true];
        });
    }
}
