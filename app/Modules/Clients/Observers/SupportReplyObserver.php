<?php

declare(strict_types=1);

namespace App\Modules\Clients\Observers;

use App\Modules\Clients\Models\SupportTicket;
use App\Modules\Clients\Notifications\SupportTicketReplyNotification;
use App\Modules\Issues\Models\Comment;
use App\Modules\Issues\Models\Issue;
use App\Modules\Projects\Models\Project;
use App\Modules\Teams\Models\WorkflowState;
use Illuminate\Support\Facades\Notification;

/**
 * Keeps a widget ticket's reporter informed: a client-visible answer from
 * the team, or the ticket being resolved. Verified identities only (an
 * email typed into a public form is never mailed). Observes the models so
 * web and MCP writes behave the same.
 */
final class SupportReplyObserver
{
    public function commentCreated(Comment $comment): void
    {
        if ($comment->visibility !== 'client' || $comment->user?->client_id !== null) {
            return;
        }

        $this->notify((int) $comment->issue_id, $comment->body, false);
    }

    public function issueUpdated(Issue $issue): void
    {
        if (! $issue->wasChanged('workflow_state_id')) {
            return;
        }

        $type = WorkflowState::query()->whereKey($issue->workflow_state_id)->value('type');
        if ($type === 'completed') {
            $this->notify((int) $issue->id, null, true);
        }
    }

    private function notify(int $issueId, ?string $reply, bool $resolved): void
    {
        $ticket = SupportTicket::query()->where('issue_id', $issueId)->where('verified', true)->first();
        if ($ticket === null || $ticket->reporter_email === null) {
            return;
        }

        $issue = Issue::query()->withoutGlobalScopes()->find($issueId);
        $project = $issue?->project_id ? Project::query()->withoutGlobalScopes()->find($issue->project_id) : null;

        Notification::route('mail', $ticket->reporter_email)->notify(
            new SupportTicketReplyNotification((string) $issue?->title, (string) $project?->name, $reply, $resolved),
        );
    }
}
