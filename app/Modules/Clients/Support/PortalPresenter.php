<?php

declare(strict_types=1);

namespace App\Modules\Clients\Support;

use App\Modules\Issues\Models\Comment;
use App\Modules\Issues\Models\Issue;
use App\Modules\Issues\Support\WorkTree;
use Illuminate\Support\Collection;

/**
 * The only place that turns internal models into what a client sees.
 * Allow-list on purpose: no assignees, emails, estimates, plans, graphs,
 * GitHub data or internal activity ever reach the portal.
 */
final class PortalPresenter
{
    /** @return array<string, mixed> */
    public static function taskSummary(Issue $issue): array
    {
        return [
            'identifier' => $issue->identifier(),
            'title' => $issue->title,
            'state' => self::state($issue),
        ];
    }

    /**
     * A historia or an épica: what was written for the client and how far it
     * is. Its tasks go as title and state only.
     *
     * @return array<string, mixed>
     */
    public static function group(WorkTree $tree, Issue $issue): array
    {
        $leaves = $tree->leaves($issue);
        $progress = WorkTree::progress($leaves);

        return [
            'identifier' => $issue->identifier(),
            'title' => $issue->title,
            'summary' => $issue->client_summary,
            'status' => self::status($leaves),
            'progress' => $progress,
            'delivery' => $tree->children($issue)->isEmpty() ? null : self::delivery($issue, $progress),
        ];
    }

    /**
     * Where a historia or an épica stands, said from its tasks so it never
     * contradicts the progress next to it.
     *
     * @param  Collection<int, Issue>  $leaves
     */
    public static function status(Collection $leaves): string
    {
        $progress = WorkTree::progress($leaves);

        return match (true) {
            $progress['total'] === 0 => $leaves->isEmpty() ? 'Sin empezar' : 'Cancelada',
            $progress['completed'] === $progress['total'] => 'Terminada',
            $progress['completed'] > 0, $leaves->contains(fn (Issue $i): bool => $i->workflowState?->type === 'started') => 'En curso',
            default => 'Sin empezar',
        };
    }

    /** @return array<string, mixed> */
    public static function task(Issue $issue): array
    {
        return [
            'identifier' => $issue->identifier(),
            'title' => $issue->title,
            // Only the summary written for the client; the description is internal.
            'description' => $issue->client_summary,
            'state' => self::state($issue),
            'epic' => $issue->parent !== null ? [
                'identifier' => $issue->parent->identifier(),
                'title' => $issue->parent->title,
            ] : null,
            'project' => $issue->project !== null ? [
                'slug' => $issue->project->slug,
                'name' => $issue->project->name,
            ] : null,
            'updated_at' => $issue->updated_at?->toIso8601String(),
        ];
    }

    /**
     * When an épica is due or was finished. Only for épicas: the dates of
     * single tasks are the team's own planning and stay internal. Never
     * "finished" while it has unfinished tasks.
     *
     * @param  array{total: int, completed: int}  $progress
     * @return array{date: string, done: bool}|null
     */
    public static function delivery(Issue $epic, array $progress): ?array
    {
        $type = $epic->workflowState?->type;
        $finished = $progress['total'] > 0 && $progress['completed'] === $progress['total'];
        if ($type === 'completed' && $epic->completed_at !== null && $progress['completed'] === $progress['total']) {
            return ['date' => $epic->completed_at->toDateString(), 'done' => true];
        }

        return in_array($type, ['completed', 'canceled'], true) || $finished || $epic->due_date === null
            ? null
            : ['date' => $epic->due_date->toDateString(), 'done' => false];
    }

    /** @return array<string, mixed> */
    public static function comment(Comment $comment, int $viewerId): array
    {
        return [
            'id' => $comment->id,
            'body' => $comment->body,
            // First name only for staff; full name for the client's own people.
            'author' => $comment->user?->client_id !== null
                ? (string) $comment->user?->name
                : (string) strtok((string) $comment->user?->name, ' '),
            'is_mine' => (int) $comment->user_id === $viewerId,
            'from_client' => $comment->user?->client_id !== null,
            'created_at' => $comment->created_at?->toIso8601String(),
        ];
    }

    /** @return array{name: string, type: string, color: string}|null */
    public static function state(?Issue $issue): ?array
    {
        $s = $issue?->workflowState;

        return $s === null ? null : ['name' => $s->name, 'type' => $s->type, 'color' => $s->color];
    }
}
