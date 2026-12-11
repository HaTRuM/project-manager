<?php

declare(strict_types=1);

namespace App\Modules\Issues\Support;

use App\Modules\Issues\Models\Issue;
use Illuminate\Support\Facades\DB;

/** Walks parent_issue_id in the database, when there is no WorkTree at hand. */
final class IssueFamily
{
    /**
     * Everything below these issues, level by level, in the same project.
     * Variants are trials of their intent, not work of their own.
     *
     * @param  list<int>  $ids
     * @param  list<int>  $stopAt  Branches not to enter.
     * @return array<int, int> issue id => parent id
     */
    public static function below(array $ids, array $stopAt = []): array
    {
        $found = [];
        $level = $ids;
        while ($level !== []) {
            $rows = DB::table('issues as c')
                ->join('issues as p', 'p.id', '=', 'c.parent_issue_id')
                ->whereIn('c.parent_issue_id', $level)
                ->whereColumn('c.project_id', 'p.project_id')
                ->whereNull('c.deleted_at')
                ->whereNull('c.variant_label')
                ->pluck('c.parent_issue_id', 'c.id');
            $level = [];
            foreach ($rows as $id => $parent) {
                if (! isset($found[$id]) && ! in_array((int) $id, $ids, true) && ! in_array((int) $id, $stopAt, true)) {
                    $found[(int) $id] = (int) $parent;
                    $level[] = (int) $id;
                }
            }
        }

        return $found;
    }

    /** @return list<int> from the direct parent up, in the same project */
    public static function above(int $id): array
    {
        $out = [];
        $cursor = DB::table('issues')->where('id', $id)->first(['id', 'project_id', 'parent_issue_id']);
        while ($cursor !== null && $cursor->parent_issue_id !== null) {
            $next = DB::table('issues')->where('id', $cursor->parent_issue_id)->whereNull('deleted_at')
                ->first(['id', 'project_id', 'parent_issue_id']);
            if ($next === null || $next->project_id !== $cursor->project_id || (int) $next->id === $id || in_array((int) $next->id, $out, true)) {
                break;
            }
            $out[] = (int) $next->id;
            $cursor = $next;
        }

        return $out;
    }

    /** Why `$parentId` can't be the parent of `$issue`, null when it can. */
    public static function parentRefusal(Issue $issue, int $parentId): ?string
    {
        if ($parentId === (int) $issue->id) {
            return 'Una tarea no puede ser su propia épica.';
        }
        $cursor = Issue::query()->withoutGlobalScopes()
            ->where('workspace_id', $issue->workspace_id)->whereNull('deleted_at')->find($parentId);
        if ($cursor === null) {
            return 'Esa épica no existe en este espacio de trabajo.';
        }

        // Walk up from the new parent: reaching this issue means a cycle.
        $seen = [];
        while ($cursor !== null && ! isset($seen[$cursor->id])) {
            if ((int) $cursor->id === (int) $issue->id) {
                return 'Esa tarea ya cuelga de esta; no puede ser su épica.';
            }
            $seen[$cursor->id] = true;
            $cursor = $cursor->parent_issue_id === null ? null
                : Issue::query()->withoutGlobalScopes()->find($cursor->parent_issue_id);
        }

        return null;
    }
}
