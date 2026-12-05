<?php

declare(strict_types=1);

namespace App\Modules\Agents\Support;

use App\Models\User;
use App\Modules\Issues\Models\Comment;
use App\Modules\Issues\Models\Issue;
use App\Modules\Issues\Support\IssueActivityRecorder;
use App\Modules\Issues\Support\IssueStarter;
use App\Modules\Teams\Models\WorkflowState;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * Passing an issue from one teammate (agent or person) to another: the
 * analyst finishes the analysis and hands it to someone more executive.
 * The issue goes back to "not started" in the new owner's queue, with a
 * handoff note saying what is done and what comes next.
 */
final class Handoff
{
    /** @return string|null error in Spanish, null when done */
    public static function check(Issue $issue): ?string
    {
        $type = $issue->workflowState?->type;
        if (in_array($type, ['completed', 'canceled'], true)) {
            return "{$issue->identifier()} ya está cerrada; crea una tarea nueva con issues-create.";
        }
        if ($issue->in_review_since !== null) {
            return "{$issue->identifier()} está en revisión: espera a que una persona la apruebe o la devuelva.";
        }

        return null;
    }

    public static function pass(Issue $issue, User $from, User $to, string $note, string $position = 'bottom'): void
    {
        DB::transaction(function () use ($issue, $from, $to, $note, $position): void {
            $recorder = app(IssueActivityRecorder::class);
            $snapshot = $recorder->snapshot($issue);

            $changes = ['assignee_user_id' => $to->id, 'sort_order' => self::slot($issue, $to->id, $position)];
            // Started work goes back to the queue of whoever picks it up next.
            if (! in_array($issue->workflowState?->type, IssueStarter::STARTABLE, true)) {
                $todo = WorkflowState::query()->where('team_id', $issue->team_id)->where('type', 'unstarted')->orderBy('position')->first();
                if ($todo !== null) {
                    $changes['workflow_state_id'] = $todo->id;
                }
            }
            $issue->forceFill($changes)->save();

            Comment::query()->create([
                'issue_id' => $issue->id,
                'user_id' => $from->id,
                'body' => "🔁 {$from->name} pasa esta tarea a {$to->name}.\n\n".trim($note),
                'visibility' => 'internal',
            ]);

            $recorder->record($issue->fresh(['labels']), $snapshot['before'], $snapshot['labelIds'], $from->id);
        });
    }

    /** sort_order that puts the issue first or last in $userId's queue. */
    private static function slot(Issue $issue, int $userId, string $position): int
    {
        $q = Issue::query()->where('workspace_id', $issue->workspace_id)->where('assignee_user_id', $userId)
            ->whereKeyNot($issue->id)->whereHas('workflowState', fn ($s) => $s->whereIn('type', IssueStarter::STARTABLE));

        return $position === 'top' ? ((int) $q->min('sort_order')) - 1 : ((int) $q->max('sort_order')) + 1;
    }

    /**
     * Sets the pick-up order of a teammate's queue. Issues not in that queue
     * are returned untouched.
     *
     * @param  list<Issue>  $issues
     * @return array{ordered: list<string>, skipped: list<string>}
     */
    public static function order(Workspace $ws, User $owner, array $issues): array
    {
        $ordered = [];
        $skipped = [];
        foreach ($issues as $i => $issue) {
            $inQueue = $issue->workspace_id === $ws->id && $issue->assignee_user_id === $owner->id
                && in_array($issue->workflowState?->type, IssueStarter::STARTABLE, true);
            if (! $inQueue) {
                $skipped[] = $issue->identifier();

                continue;
            }
            Issue::query()->whereKey($issue->id)->update(['sort_order' => $i + 1]);
            $ordered[] = $issue->identifier();
        }

        return ['ordered' => $ordered, 'skipped' => $skipped];
    }
}
