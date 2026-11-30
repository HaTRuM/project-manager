<?php

declare(strict_types=1);

namespace App\Modules\Issues\Mcp\Tools;

use App\Modules\Issues\Models\Issue;
use App\Modules\Projects\Models\Project;
use App\Modules\Projects\Models\ProjectMilestone;
use App\Modules\Teams\Models\Label;
use App\Modules\Teams\Models\Team;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Support\Str;

/**
 * Shared lookups for the Issues MCP tools.
 *
 * Every helper here is workspace-scoped on purpose: an MCP caller must never
 * be able to reach an issue, team or label outside the workspace resolved by
 * `ResolvesWorkspace::bindWorkspace()`.
 */
trait ResolvesIssueRefs
{
    /**
     * Resolve a "TEAMKEY-N" identifier to an issue inside the workspace.
     *
     * @return array{0: ?Issue, 1: ?string} [issue, error message]
     */
    private function findIssueByIdentifier(Workspace $workspace, string $identifier): array
    {
        $identifier = trim($identifier);

        if (preg_match('/^([A-Za-z]+)-(\d+)$/', $identifier, $matches) !== 1) {
            return [null, "Invalid issue identifier '{$identifier}'. Expected TEAMKEY-N (e.g. \"LAM-275\")."];
        }

        $key = strtoupper($matches[1]);

        $team = Team::query()
            ->where('workspace_id', $workspace->getKey())
            ->where('key', $key)
            ->first();

        if ($team === null) {
            return [null, "Team '{$key}' not found in workspace '{$workspace->slug}'."];
        }

        $issue = Issue::query()
            ->where('team_id', $team->getKey())
            ->where('number', (int) $matches[2])
            ->with('team:id,key')
            ->first();

        if ($issue === null) {
            return [null, $key.'-'.$matches[2].' not found.'];
        }

        return [$issue, null];
    }

    /**
     * Resolve the issue a caller means: a "TEAMKEY-N" identifier, or words
     * from its title (`query`, or an `identifier` that is not TEAMKEY-N —
     * voice clients often pass the title there). Title matching ignores case
     * and accents and needs every word of 3+ letters; archived issues never
     * match. Several matches → an error listing them so the caller can pick.
     *
     * Transcribed speech mangles identifiers ("ENG 3", "eng3"): those count
     * as an identifier when the team key exists, so "fase 2" stays a title.
     *
     * `$preferOpen` lets a read pick the single open match among closed
     * ones; writes keep it off so they never act on a guess.
     *
     * @return array{0: ?Issue, 1: ?string, 2: bool} [issue, error message, matched by title]
     */
    private function resolveIssueRef(Workspace $workspace, ?string $identifier, ?string $query, bool $preferOpen = false): array
    {
        $identifier = trim((string) $identifier);
        $text = $identifier !== '' ? $identifier : trim((string) $query);

        if ($text === '') {
            return [null, 'Pass identifier (TEAMKEY-N, e.g. "LAM-275") or query (words from the issue title).', false];
        }

        if ($identifier !== '' && preg_match('/^[A-Za-z]+-\d+$/', $identifier) === 1) {
            [$issue, $error] = $this->findIssueByIdentifier($workspace, $identifier);

            return [$issue, $error, false];
        }

        if (preg_match('/^([A-Za-z]+)\s*-?\s*(\d+)$/', $text, $m) === 1
            && Team::query()->where('workspace_id', $workspace->getKey())->where('key', strtoupper($m[1]))->exists()) {
            [$issue, $error] = $this->findIssueByIdentifier($workspace, $m[1].'-'.$m[2]);

            return [$issue, $error, false];
        }

        [$issue, $error] = $this->findIssueByTitle($workspace, $text, $preferOpen);

        return [$issue, $error, true];
    }

    /**
     * @return array{0: ?Issue, 1: ?string}
     */
    private function findIssueByTitle(Workspace $workspace, string $text, bool $preferOpen): array
    {
        $normalize = static fn (string $s): string => Str::lower(Str::ascii($s));
        $words = array_values(array_filter(
            preg_split('/[^a-z0-9]+/', $normalize($text)) ?: [],
            static fn (string $w): bool => mb_strlen($w) >= 3 || ctype_digit($w),
        ));

        if ($words === []) {
            return [null, "«{$text}» es demasiado corto para buscar una tarea. Di el identificador (p. ej. ENG-12) o más palabras del título."];
        }

        $matches = Issue::query()
            ->where('workspace_id', $workspace->getKey())
            ->whereNull('archived_at')
            ->with(['team:id,key', 'workflowState:id,name,type'])
            ->get(['id', 'team_id', 'number', 'title', 'workflow_state_id', 'updated_at'])
            ->filter(static function (Issue $issue) use ($normalize, $words): bool {
                $title = $normalize((string) $issue->title);
                foreach ($words as $word) {
                    if (! str_contains($title, $word)) {
                        return false;
                    }
                }

                return true;
            });

        if ($matches->isEmpty()) {
            return [null, "Ninguna tarea coincide con «{$text}». Prueba con otras palabras del título o con el identificador (p. ej. ENG-12)."];
        }

        $isOpen = static fn (Issue $i): bool => ! in_array($i->workflowState?->type, ['completed', 'canceled'], true);
        $open = $matches->filter($isOpen);

        $exact = $matches->filter(static fn (Issue $i): bool => $normalize((string) $i->title) === $normalize($text));
        $pick = match (true) {
            $matches->count() === 1 => $matches->first(),
            $exact->count() === 1 => $exact->first(),
            $preferOpen && $open->count() === 1 => $open->first(),
            default => null,
        };

        if ($pick !== null) {
            // The search loaded a few columns only; callers need the whole row.
            return [Issue::query()->with('team:id,key')->findOrFail($pick->getKey()), null];
        }

        $candidates = $matches
            ->sortByDesc('updated_at')
            ->sortBy(static fn (Issue $i): int => $isOpen($i) ? 0 : 1)
            ->take(5)
            ->map(fn (Issue $i): string => $this->issueIdentifier($i).' «'.$i->title.'»'
                .($i->workflowState ? ' ('.$i->workflowState->name.')' : ''))
            ->implode(', ');

        return [null, "Varias tareas coinciden con «{$text}»: {$candidates}. ¿Cuál? Repite con su identificador."];
    }

    /** "TEAMKEY-N" for an issue, using the issue's OWN team (not the caller's). */
    private function issueIdentifier(Issue $issue): string
    {
        $key = $issue->relationLoaded('team')
            ? ($issue->team?->key ?? '')
            : (string) (Team::query()->whereKey($issue->team_id)->value('key') ?? '');

        return $key.'-'.$issue->number;
    }

    /**
     * Map label names to the team's label ids, case-insensitively, and report
     * back exactly which names matched and which did not. The old behaviour
     * silently dropped unknown names through a `whereIn`, so a typo looked
     * like success.
     *
     * @param  array<int,string>  $names
     * @return array{ids: list<int>, applied: list<string>, unknown: list<string>}
     */
    private function resolveTeamLabels(int $teamId, array $names): array
    {
        $labels = Label::query()
            ->where('team_id', $teamId)
            ->get(['id', 'name']);

        /** @var array<string, array{id:int,name:string}> $byLower */
        $byLower = [];
        foreach ($labels as $label) {
            $byLower[mb_strtolower((string) $label->name)] = [
                'id' => (int) $label->id,
                'name' => (string) $label->name,
            ];
        }

        $ids = [];
        $applied = [];
        $unknown = [];

        foreach ($names as $name) {
            $name = trim((string) $name);
            if ($name === '') {
                continue;
            }

            $match = $byLower[mb_strtolower($name)] ?? null;
            if ($match === null) {
                $unknown[] = $name;

                continue;
            }

            if (! in_array($match['id'], $ids, true)) {
                $ids[] = $match['id'];
                $applied[] = $match['name'];
            }
        }

        return [
            'ids' => $ids,
            'applied' => $applied,
            'unknown' => array_values(array_unique($unknown)),
        ];
    }

    /**
     * Resolve a milestone reference — its numeric id, or its name compared
     * case-insensitively — inside ONE project. A milestone only means
     * something within its project, so a name is never matched workspace-wide,
     * and the error lists what the caller can pick instead.
     *
     * @return array{0: ?int, 1: ?string} [milestone id, error message]
     */
    private function resolveProjectMilestone(?int $projectId, string $reference): array
    {
        $reference = trim($reference);

        if ($projectId === null) {
            return [null, 'The issue has no project, so it cannot join a milestone. '
                .'Pass project_slug in the same call or set the project first.'];
        }

        $projectName = (string) (Project::query()->whereKey($projectId)->value('name') ?? $projectId);

        $milestones = ProjectMilestone::query()
            ->where('project_id', $projectId)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['id', 'name']);

        if (ctype_digit($reference)) {
            $byId = $milestones->firstWhere('id', (int) $reference);
            if ($byId !== null) {
                return [(int) $byId->id, null];
            }
        }

        $describe = static fn (ProjectMilestone $m): string => "{$m->name} (id {$m->id})";

        $matches = $milestones->filter(
            static fn (ProjectMilestone $m): bool => mb_strtolower((string) $m->name) === mb_strtolower($reference)
        );

        if ($matches->count() > 1) {
            return [null, sprintf(
                "Milestone name '%s' is ambiguous in project '%s'. Pass its id instead: %s.",
                $reference,
                $projectName,
                $matches->map($describe)->implode(', '),
            )];
        }

        if ($matches->count() === 1) {
            return [(int) $matches->first()->id, null];
        }

        $available = $milestones->map($describe)->implode(', ');

        return [null, sprintf(
            "Milestone '%s' not found in project '%s'. Available: %s.",
            $reference,
            $projectName,
            $available !== '' ? $available : 'none yet — create one with projects-add-milestone',
        )];
    }
}
