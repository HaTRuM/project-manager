<?php

declare(strict_types=1);

namespace App\Modules\Review\Support;

use App\Modules\Issues\Models\Issue;
use App\Modules\Review\Models\IssueCriterion;
use Illuminate\Support\Facades\DB;

/** Replaces an issue's acceptance criteria, keeping ids of unchanged lines. */
final class Criteria
{
    /**
     * @param  list<string>  $lines
     * @return list<array{id: int, text: string}>
     */
    public static function replace(Issue $issue, array $lines): array
    {
        $lines = array_values(array_filter(array_map(
            fn ($l): string => trim(preg_replace('/^\s*(?:[-*•]|\d+[.)]|\[[ x]\])\s*/u', '', (string) $l) ?? ''),
            $lines,
        ), fn (string $l): bool => $l !== ''));
        $lines = array_slice(array_values(array_unique($lines)), 0, 30);

        DB::transaction(function () use ($issue, $lines): void {
            $existing = IssueCriterion::query()->where('issue_id', $issue->id)->get()->keyBy('text');
            $keep = [];
            foreach ($lines as $pos => $text) {
                $row = $existing->get($text) ?? new IssueCriterion(['issue_id' => $issue->id, 'text' => $text]);
                $row->position = $pos;
                $row->save();
                $keep[] = $row->id;
            }
            IssueCriterion::query()->where('issue_id', $issue->id)->whereNotIn('id', $keep)->delete();
        });

        return self::of($issue);
    }

    /** @return list<array{id: int, text: string}> */
    public static function of(Issue $issue): array
    {
        return IssueCriterion::query()->where('issue_id', $issue->id)->orderBy('position')->orderBy('id')
            ->get(['id', 'text'])->map(fn ($c): array => ['id' => $c->id, 'text' => $c->text])->all();
    }
}
