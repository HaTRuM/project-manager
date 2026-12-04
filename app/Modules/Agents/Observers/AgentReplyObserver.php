<?php

declare(strict_types=1);

namespace App\Modules\Agents\Observers;

use App\Models\User;
use App\Modules\Agents\Jobs\DeliverAgentWebhook;
use App\Modules\Agents\Support\AgentEvents;
use App\Modules\Issues\Models\Comment;
use App\Modules\Issues\Models\Issue;
use App\Modules\Workspaces\Models\WorkspaceMember;

/**
 * A question from an agent waits until a HUMAN teammate answers on the
 * issue — through the web, MCP or anywhere else comments are created.
 * Other agents and client contacts (portal) do not count as an answer.
 */
final class AgentReplyObserver
{
    public function created(Comment $comment): void
    {
        if ($comment->is_question) {
            return;
        }
        $issue = Issue::query()->withoutGlobalScopes()->with('team:id,key')->find($comment->issue_id);
        if ($issue === null || $issue->waiting_reply_since === null) {
            return;
        }

        $author = User::query()->find($comment->user_id);
        if ($author === null || $author->isAgent() || $author->isClient()) {
            return;
        }
        $isTeammate = WorkspaceMember::query()
            ->where('workspace_id', $issue->workspace_id)
            ->where('user_id', $author->id)
            ->whereIn('role', ['owner', 'admin', 'member'])
            ->exists();
        if (! $isTeammate) {
            return;
        }

        $issue->forceFill(['waiting_reply_since' => null])->saveQuietly();

        $assignee = $issue->assignee_user_id ? User::query()->find($issue->assignee_user_id) : null;
        if ($assignee !== null && $assignee->isAgent()) {
            DeliverAgentWebhook::dispatch($assignee->id, 'question.answered', AgentEvents::issuePayload($issue, $author->id) + [
                'answer' => mb_substr(strip_tags((string) $comment->body), 0, 2000),
            ])->afterCommit();
        }
    }
}
