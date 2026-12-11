<?php

declare(strict_types=1);

namespace App\Modules\Review\Support;

use App\Models\User;
use App\Modules\Issues\Models\Comment;
use App\Modules\Issues\Models\Issue;
use App\Modules\Issues\Support\IssueActivityRecorder;
use App\Modules\Projects\Models\Project;
use App\Modules\Teams\Models\Label;
use App\Modules\Teams\Models\Team;
use App\Modules\Teams\Models\WorkflowState;
use App\Modules\Workspaces\Models\Workspace;
use App\Support\Palette;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Ideas: an agent proposes something new for a project and a person decides.
 * An idea is an issue in the team's "Por revisar" (triage) state labelled
 * "Idea". Accepted as a task it goes to "Pendiente"; as a user story, to the
 * Backlog with the "Historia" label; discarded, it is cancelled with the
 * reason, so agents can read what was turned down and not propose it again.
 */
final class Ideas
{
    public const LABEL = 'Idea';

    public const STORY_LABEL = 'Historia';

    /** Pending ideas an agent may leave per project before someone decides. */
    public const MAX_PENDING = 5;

    private const AS_STORY = 'Propuesta como historia de usuario.';

    private const AS_TASK = 'Propuesta como tarea.';

    private const DISCARDED = 'Idea descartada';

    /** Ideas of the workspace (any status). */
    public static function query(Workspace $ws): Builder
    {
        return Issue::query()->where('workspace_id', $ws->id)->whereNull('archived_at')
            ->whereHas('labels', fn ($q) => $q->where('name', self::LABEL));
    }

    public static function pending(Workspace $ws): Builder
    {
        return self::query($ws)->whereHas('workflowState', fn ($q) => $q->where('type', 'triage'));
    }

    /**
     * The team an idea for this project lands in: the given key, else the
     * project's only team, else the workspace's only team.
     *
     * @return array{0: ?Team, 1: ?string} team, or an error in Spanish
     */
    public static function teamFor(Workspace $ws, Project $project, ?string $key): array
    {
        if (filled($key)) {
            $team = Team::query()->where('workspace_id', $ws->id)->where('key', strtoupper((string) $key))->first();

            return $team ? [$team, null] : [null, "No hay ningún equipo con la clave {$key}."];
        }
        $teams = $project->teams()->get();
        if ($teams->count() === 1) {
            return [$teams->first(), null];
        }
        $all = Team::query()->where('workspace_id', $ws->id)->get();
        if ($teams->isEmpty() && $all->count() === 1) {
            return [$all->first(), null];
        }

        return [null, 'Indica team_key: el proyecto tiene varios equipos ('.($teams->isEmpty() ? $all : $teams)->pluck('key')->implode(', ').').'];
    }

    /** @return string|null why it can't be proposed, null when it can */
    public static function refusal(Workspace $ws, Project $project, string $title): ?string
    {
        $same = self::query($ws)->where('project_id', $project->id)->with(['team:id,key', 'workflowState'])->get()
            ->first(fn (Issue $i) => self::normal($i->title) === self::normal($title));
        if ($same !== null) {
            $status = self::status($same);

            return "Ya hay una idea igual: {$same->identifier()} ({$status}). Mira ideas-list antes de proponer.";
        }
        if (self::pending($ws)->where('project_id', $project->id)->count() >= self::MAX_PENDING) {
            return 'Este proyecto ya tiene '.self::MAX_PENDING.' ideas esperando decisión. Espera a que se decidan.';
        }

        return null;
    }

    public static function propose(Workspace $ws, Project $project, Team $team, User $by, string $title, string $why, string $kind): Issue
    {
        return DB::transaction(function () use ($ws, $project, $team, $by, $title, $why, $kind): Issue {
            $triage = WorkflowState::query()->where('team_id', $team->id)
                ->orderByRaw("CASE type WHEN 'triage' THEN 0 WHEN 'backlog' THEN 1 ELSE 2 END")
                ->orderBy('position')->firstOrFail();

            $issue = Issue::query()->create([
                'workspace_id' => $ws->id,
                'team_id' => $team->id,
                'project_id' => $project->id,
                'number' => $team->claimNextIssueNumber(),
                'title' => Str::limit(trim($title), 240, '…'),
                'description' => trim($why)."\n\n".($kind === 'historia' ? self::AS_STORY : self::AS_TASK),
                'workflow_state_id' => $triage->id,
                'priority' => 0,
                'creator_user_id' => $by->id,
            ]);
            $issue->labels()->syncWithoutDetaching([self::label($team, self::LABEL)->id]);
            app(IssueActivityRecorder::class)->created($issue, $by->id);

            return $issue;
        });
    }

    /** $as: "tarea" goes to Pendiente, "historia" to the Backlog. */
    public static function accept(Issue $issue, User $by, string $as): void
    {
        DB::transaction(function () use ($issue, $by, $as): void {
            $recorder = app(IssueActivityRecorder::class);
            $snapshot = $recorder->snapshot($issue);
            $type = $as === 'historia' ? 'backlog' : 'unstarted';
            $state = WorkflowState::query()->where('team_id', $issue->team_id)->where('type', $type)->orderBy('position')->first();
            if ($state !== null) {
                $issue->forceFill(['workflow_state_id' => $state->id])->save();
            }
            if ($as === 'historia') {
                $issue->labels()->syncWithoutDetaching([self::label($issue->team, self::STORY_LABEL)->id]);
            }
            Comment::query()->create([
                'issue_id' => $issue->id,
                'user_id' => $by->id,
                'body' => $as === 'historia'
                    ? "{$by->name} acepta la idea como historia de usuario: pasa al backlog."
                    : "{$by->name} acepta la idea como tarea: pasa a pendiente.",
                'visibility' => 'internal',
            ]);
            $recorder->record($issue->fresh(['labels']), $snapshot['before'], $snapshot['labelIds'], $by->id);
        });
    }

    public static function discard(Issue $issue, User $by, ?string $reason): void
    {
        DB::transaction(function () use ($issue, $by, $reason): void {
            $recorder = app(IssueActivityRecorder::class);
            $snapshot = $recorder->snapshot($issue);
            $state = WorkflowState::query()->where('team_id', $issue->team_id)->where('type', 'canceled')->orderBy('position')->first();
            if ($state !== null) {
                $issue->forceFill(['workflow_state_id' => $state->id])->save();
            }
            $reason = trim((string) $reason);
            Comment::query()->create([
                'issue_id' => $issue->id,
                'user_id' => $by->id,
                'body' => self::DISCARDED." por {$by->name}".($reason !== '' ? ": {$reason}" : '.'),
                'visibility' => 'internal',
            ]);
            $recorder->record($issue->fresh(['labels']), $snapshot['before'], $snapshot['labelIds'], $by->id);
        });
    }

    public static function isIdea(Issue $issue): bool
    {
        return $issue->labels()->where('name', self::LABEL)->exists();
    }

    /** pendiente | tarea | historia | descartada */
    public static function status(Issue $issue): string
    {
        return match ($issue->workflowState?->type) {
            'triage' => 'pendiente',
            'canceled' => 'descartada',
            default => $issue->labels->contains('name', self::STORY_LABEL) ? 'historia' : 'tarea',
        };
    }

    /** @return array<string, mixed> */
    public static function present(Issue $issue): array
    {
        $description = (string) $issue->description;
        $reason = null;
        if ($issue->workflowState?->type === 'canceled') {
            $body = Comment::query()->where('issue_id', $issue->id)->where('body', 'like', self::DISCARDED.'%')->latest('id')->value('body');
            $reason = $body !== null && str_contains($body, ': ') ? Str::after($body, ': ') : null;
        }

        return [
            'identifier' => $issue->identifier(),
            'title' => $issue->title,
            'why' => trim(str_replace([self::AS_STORY, self::AS_TASK], '', $description)),
            'suggested' => str_contains($description, self::AS_STORY) ? 'historia' : 'tarea',
            'status' => self::status($issue),
            'discard_reason' => $reason,
            'project' => $issue->project?->name,
            'proposed_by' => $issue->creator?->name,
            'proposed_by_agent' => (bool) $issue->creator?->is_agent,
            'since' => $issue->created_at?->toIso8601String(),
        ];
    }

    public static function storyLabel(Team $team): Label
    {
        return self::label($team, self::STORY_LABEL);
    }

    private static function label(Team $team, string $name): Label
    {
        return Label::query()->firstOrCreate(['team_id' => $team->id, 'name' => $name], ['color' => Palette::STATE_TRIAGE]);
    }

    private static function normal(string $s): string
    {
        return Str::of($s)->lower()->ascii()->replaceMatches('/[^a-z0-9]+/', ' ')->trim()->toString();
    }
}
