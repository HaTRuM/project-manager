<?php

declare(strict_types=1);

namespace App\Modules\Issues\Support;

use App\Models\User;
use App\Modules\Issues\Models\Comment;
use App\Modules\Issues\Models\Issue;
use App\Modules\Issues\Models\IssueActivity;
use App\Modules\Issues\Models\IssueSubscription;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The inbox: what OTHER people (or agents) did on issues the user is part of
 * — created, assigned, commented on or subscribed to — one entry per issue,
 * newest first, saying what happened. The user's own changes never show
 * (they already know), and neither do changes made with their own token.
 *
 * Read state lives in inbox_reads: per issue once opened, plus a
 * workspace-wide "read everything up to" row (issue_id null).
 */
final class InboxFeed
{
    private const DAYS = 30;

    private const LIMIT = 60;

    /** Lower = more telling when several changes come together. */
    private const RANK = ['question' => -1, 'commented' => 0, 'assigned' => 1, 'status_changed' => 2, 'created' => 3, 'priority_changed' => 4];

    /**
     * @return list<array{issue: Issue, occurred_at: Carbon, kind: string, actor: ?User, summary: string, snippet: ?string, count: int, unread: bool}>
     */
    public function for(User $user, Workspace $workspace): array
    {
        $userId = (int) $user->getKey();
        $since = now()->subDays(self::DAYS);
        $issueIds = $this->involvedIssueIds($userId, $workspace);
        if ($issueIds === []) {
            return [];
        }

        $events = collect();

        IssueActivity::query()
            ->whereIn('issue_id', $issueIds)
            ->where('occurred_at', '>=', $since)
            ->where(fn ($q) => $q->whereNull('actor_user_id')->orWhere('actor_user_id', '!=', $userId))
            ->with('actor:id,name,email')
            ->orderByDesc('occurred_at')
            ->limit(500)
            ->get()
            ->each(function (IssueActivity $a) use ($events, $userId): void {
                $summary = $this->describe($a, $userId);
                if ($summary !== null) {
                    $events->push(['issue_id' => (int) $a->issue_id, 'at' => $a->occurred_at, 'kind' => $a->kind,
                        'actor' => $a->actor, 'summary' => $summary, 'snippet' => null]);
                }
            });

        Comment::query()
            ->whereIn('issue_id', $issueIds)
            ->where('created_at', '>=', $since)
            ->where('user_id', '!=', $userId)
            ->with('user:id,name,email')
            ->orderByDesc('created_at')
            ->limit(300)
            ->get()
            ->each(function (Comment $c) use ($events): void {
                $events->push(['issue_id' => (int) $c->issue_id, 'at' => $c->created_at,
                    'kind' => $c->is_question ? 'question' : 'commented',
                    'actor' => $c->user, 'summary' => $c->is_question ? 'pregunta y espera tu respuesta' : 'comentó',
                    'snippet' => $this->snippet((string) $c->body)]);
            });

        if ($events->isEmpty()) {
            return [];
        }

        $reads = $this->reads($userId, $workspace);
        $issues = Issue::query()
            ->whereIn('id', $events->pluck('issue_id')->unique())
            ->with(['team:id,key,name,color', 'workflowState:id,name,type,color'])
            ->get()
            ->keyBy('id');

        return $events
            ->groupBy('issue_id')
            ->map(function (Collection $group, int $issueId) use ($issues, $reads): ?array {
                $issue = $issues->get($issueId);
                if ($issue === null) {
                    return null;
                }
                $sorted = $group->sortByDesc(fn (array $e) => $e['at']->getTimestamp())->values();
                // What to say: the most telling change of the last hour of activity
                // (a comment or a state change says more than a title tweak).
                $recent = $sorted->filter(fn (array $e) => $e['at']->gte($sorted->first()['at']->copy()->subHour()));
                $latest = $recent->sortBy(fn (array $e) => self::RANK[$e['kind']] ?? 9)->first();
                $readAt = max($reads['all'] ?? null, $reads[$issueId] ?? null);
                $unseen = $readAt === null ? $sorted->count() : $sorted->filter(fn (array $e) => $e['at']->gt($readAt))->count();
                // A comment says more than "changed the description": prefer it as the snippet.
                $comment = $sorted->first(fn (array $e) => in_array($e['kind'], ['question', 'commented'], true));

                return [
                    'issue' => $issue,
                    'occurred_at' => $sorted->first()['at'],
                    'kind' => $latest['kind'],
                    'actor' => $latest['actor'],
                    'summary' => $latest['summary'],
                    'snippet' => $latest['snippet'] ?? $comment['snippet'] ?? null,
                    'count' => $sorted->count(),
                    'unread' => $unseen > 0,
                    'waiting_reply' => $issue->waiting_reply_since !== null,
                ];
            })
            ->filter()
            ->sortByDesc(fn (array $e) => $e['occurred_at']->getTimestamp())
            ->take(self::LIMIT)
            ->values()
            ->all();
    }

    public function markRead(User $user, Workspace $workspace, ?Issue $issue = null): void
    {
        DB::table('inbox_reads')->updateOrInsert(
            ['user_id' => $user->getKey(), 'workspace_id' => $workspace->id, 'issue_id' => $issue?->id],
            ['read_at' => now(), 'updated_at' => now(), 'created_at' => now()],
        );
    }

    public function unreadCount(User $user, Workspace $workspace): int
    {
        return count(array_filter($this->for($user, $workspace), fn (array $e): bool => $e['unread']));
    }

    /** @return list<int> */
    private function involvedIssueIds(int $userId, Workspace $workspace): array
    {
        $commented = Comment::query()->where('user_id', $userId)->select('issue_id');
        $subscribed = IssueSubscription::query()->where('user_id', $userId)->select('issue_id');

        return Issue::query()
            ->where('workspace_id', $workspace->id)
            ->whereNull('archived_at')
            ->where(fn ($q) => $q
                ->where('creator_user_id', $userId)
                ->orWhere('assignee_user_id', $userId)
                ->orWhereIn('id', $commented)
                ->orWhereIn('id', $subscribed))
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    /** @return array<int|string, Carbon> keyed by issue id, plus 'all' */
    private function reads(int $userId, Workspace $workspace): array
    {
        $out = [];
        foreach (DB::table('inbox_reads')->where('user_id', $userId)->where('workspace_id', $workspace->id)->get() as $row) {
            $out[$row->issue_id === null ? 'all' : (int) $row->issue_id] = Carbon::parse($row->read_at);
        }

        return $out;
    }

    /** Spanish, after the actor's name: "Ana movió a En curso". Null = not worth a notification. */
    private function describe(IssueActivity $a, int $userId): ?string
    {
        $p = (array) ($a->payload ?? []);

        return match ($a->kind) {
            'created' => 'creó la tarea',
            'status_changed' => 'la movió a '.($p['to']['name'] ?? 'otro estado'),
            'assigned' => (int) ($p['user_id'] ?? 0) === $userId ? 'te la asignó' : 'la asignó a '.($p['user_name'] ?? 'otra persona'),
            'unassigned' => 'quitó el responsable',
            'priority_changed' => 'cambió la prioridad',
            'title_changed' => 'cambió el título',
            'description_changed' => 'editó la descripción',
            'project_set' => 'la movió al proyecto '.($p['name'] ?? $p['project_name'] ?? ''),
            'cycle_set' => 'la metió en un sprint',
            'cycle_unset' => 'la sacó del sprint',
            'milestone_set' => 'le puso un hito',
            'due_date_changed' => 'cambió la fecha límite',
            'label_added' => 'añadió una etiqueta',
            'resource_added' => 'añadió un enlace',
            'branch_linked', 'pull_request' => 'enlazó código',
            'branch_merged' => 'fusionó la rama',
            'archived' => 'la archivó',
            'unarchived' => 'la desarchivó',
            default => null,
        };
    }

    private function snippet(string $body): string
    {
        $text = trim(preg_replace('/\s+/', ' ', strip_tags($body)) ?? '');

        return mb_strlen($text) > 220 ? mb_substr($text, 0, 220).'…' : $text;
    }
}
