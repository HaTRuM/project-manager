<?php

declare(strict_types=1);

namespace App\Modules\Issues\Support;

use App\Modules\Issues\Models\Issue;
use App\Modules\Review\Support\Ideas;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * How work is structured, read from parent_issue_id alone:
 *
 *   área / épica  →  has historias below
 *   historia      →  has tareas below, or is labelled "Historia"
 *   tarea         →  has nothing below
 *
 * Nobody classifies anything: giving a story to an épica of plain tasks
 * turns that épica into an area by itself. A child counts only inside its
 * parent's project. Everything that shows or measures stories uses this.
 */
final class WorkTree
{
    /** @var Collection<int, Issue> by id */
    private Collection $issues;

    /** @var Collection<int, Collection<int, Issue>> */
    private Collection $children;

    /** @param Collection<int, Issue> $issues In display order, loaded with self::relations(). */
    public function __construct(Collection $issues)
    {
        $this->issues = $issues->keyBy('id');
        $this->children = $issues
            ->filter(fn (Issue $i): bool => $this->parent($i) !== null)
            ->groupBy('parent_issue_id');
    }

    /** @return array<int|string, mixed> */
    public static function relations(): array
    {
        return [
            'team' => fn ($q) => $q->withoutGlobalScopes(),
            'workflowState',
            'labels' => fn ($q) => $q->withoutGlobalScopes(),
        ];
    }

    /**
     * Leaves out what is never part of the work as shown to a client:
     * archived issues, variants (internal trials) and ideas nobody accepted.
     *
     * @param  Builder<Issue>  $query
     * @return Builder<Issue>
     */
    public static function presentable(Builder $query): Builder
    {
        return $query
            ->whereNull('issues.archived_at')
            ->whereNull('issues.deleted_at')
            ->whereNull('issues.variant_label')
            ->whereNot(fn ($q) => $q
                ->whereHas('labels', fn ($l) => $l->withoutGlobalScopes()->where('name', Ideas::LABEL))
                ->whereHas('workflowState', fn ($w) => $w->whereIn('type', ['triage', 'canceled'])));
    }

    /** @return Collection<int, Issue> */
    public function all(): Collection
    {
        return $this->issues->values();
    }

    public function find(int $id): ?Issue
    {
        return $this->issues->get($id);
    }

    public function parent(Issue $issue): ?Issue
    {
        $parent = $issue->parent_issue_id === null ? null : $this->issues->get($issue->parent_issue_id);

        return $parent !== null && $parent->project_id === $issue->project_id && $parent->id !== $issue->id ? $parent : null;
    }

    /** @return Collection<int, Issue> */
    public function children(Issue $issue): Collection
    {
        return ($this->children->get($issue->id) ?? collect())->values();
    }

    public function isTask(Issue $issue): bool
    {
        return $this->children($issue)->isEmpty() && ! $issue->labels->contains('name', Ideas::STORY_LABEL);
    }

    public function isArea(Issue $issue): bool
    {
        return $this->children($issue)->contains(fn (Issue $c): bool => ! $this->isTask($c));
    }

    public function isStory(Issue $issue): bool
    {
        return ! $this->isTask($issue) && ! $this->isArea($issue);
    }

    /** @return Collection<int, Issue> issues hanging from nothing visible */
    public function roots(): Collection
    {
        return $this->issues->filter(fn (Issue $i): bool => $this->parent($i) === null)->values();
    }

    /** @return Collection<int, Issue> every area, also those inside another one */
    public function areas(): Collection
    {
        return $this->issues->filter(fn (Issue $i): bool => $this->isArea($i))->values();
    }

    /**
     * The work that measures progress: what has nothing below. A story
     * without tasks yet measures itself.
     *
     * @return Collection<int, Issue>
     */
    public function leaves(?Issue $of = null): Collection
    {
        if ($of === null) {
            return $this->issues->filter(fn (Issue $i): bool => $this->children($i)->isEmpty())->values();
        }

        $out = collect();
        $seen = [];
        $stack = [$of];
        while ($stack !== []) {
            $issue = array_pop($stack);
            if (isset($seen[$issue->id])) {
                continue;
            }
            $seen[$issue->id] = true;
            $children = $this->children($issue);
            if ($children->isEmpty()) {
                $out->push($issue);
            }
            array_push($stack, ...$children->reverse()->values()->all());
        }

        return $out;
    }

    /**
     * Finished over not cancelled. Rounded down: 100 % means all of it.
     *
     * @param  Collection<int, Issue>  $leaves
     * @return array{total: int, completed: int, percent: int}
     */
    public static function progress(Collection $leaves): array
    {
        $types = $leaves->map(fn (Issue $i): ?string => $i->workflowState?->type)->reject(fn (?string $t): bool => $t === 'canceled');
        $total = $types->count();
        $completed = $types->filter(fn (?string $t): bool => $t === 'completed')->count();

        return ['total' => $total, 'completed' => $completed, 'percent' => $total === 0 ? 0 : intdiv($completed * 100, $total)];
    }
}
