<?php

declare(strict_types=1);

namespace App\Modules\Review\Support;

use App\Models\User;
use App\Modules\Agents\Support\WhoAnswers;
use App\Modules\Issues\Models\Comment;
use App\Modules\Issues\Models\Issue;
use App\Modules\Review\Models\IssueQuestion;
use Illuminate\Support\Facades\DB;

/**
 * Questions a human must answer on an issue. Asking marks the issue as
 * waiting; answering the last open one posts every answer as one comment,
 * which is what releases the issue back to the agent (AgentReplyObserver).
 */
final class Questions
{
    /**
     * @param  list<array{text: string, options?: list<string>|null}>  $items
     * @return array{questions: list<IssueQuestion>, notified: list<string>}
     */
    public static function ask(Issue $issue, User $by, array $items): array
    {
        return DB::transaction(function () use ($issue, $by, $items): array {
            $start = (int) IssueQuestion::query()->where('issue_id', $issue->id)->max('position');
            $created = [];
            foreach (array_values($items) as $i => $item) {
                $options = array_values(array_filter(array_map(
                    fn ($o) => mb_substr(trim((string) $o), 0, 300), (array) ($item['options'] ?? [])
                )));
                $created[] = IssueQuestion::query()->create([
                    'issue_id' => $issue->id,
                    'position' => $start + $i + 1,
                    'body' => trim($item['text']),
                    'options' => $options === [] ? null : array_slice($options, 0, 6),
                    'asked_by_user_id' => $by->id,
                ]);
            }

            $lines = collect($created)->map(fn (IssueQuestion $q, int $i) => ($i + 1).'. '.$q->body
                .($q->options ? ' ('.implode(' / ', $q->options).')' : ''))->implode("\n");
            Comment::query()->create([
                'issue_id' => $issue->id,
                'user_id' => $by->id,
                'body' => (count($created) === 1 ? "❓ Pregunta:\n" : '❓ '.count($created)." preguntas:\n").$lines,
                'visibility' => 'internal',
                'is_question' => true,
            ]);
            $issue->forceFill(['waiting_reply_since' => now()])->saveQuietly();

            return ['questions' => $created, 'notified' => WhoAnswers::subscribe($issue, $by->id)];
        });
    }

    /** @return bool true when this was the last open question of the issue */
    public static function answer(IssueQuestion $q, User $by, string $answer): bool
    {
        return DB::transaction(function () use ($q, $by, $answer): bool {
            $q->forceFill([
                'answer' => trim($answer),
                'answered_by_user_id' => $by->id,
                'answered_at' => now(),
                'reported_at' => null, // a changed answer is sent back again
            ])->save();

            $open = IssueQuestion::query()->where('issue_id', $q->issue_id)->whereNull('answered_at')->exists();
            if ($open) {
                return false;
            }

            // Every answer not yet sent back, in one comment.
            $round = IssueQuestion::query()->where('issue_id', $q->issue_id)
                ->whereNotNull('answered_at')->whereNull('reported_at')->orderBy('position')->get();
            IssueQuestion::query()->whereIn('id', $round->pluck('id'))->update(['reported_at' => now()]);
            $body = "✅ Respuestas:\n".$round->map(fn (IssueQuestion $r) => "{$r->position}. {$r->body}\n→ {$r->answer}")->implode("\n\n");
            Comment::query()->create([
                'issue_id' => $q->issue_id,
                'user_id' => $by->id,
                'body' => $body,
                'visibility' => 'internal',
            ]);

            return true;
        });
    }

    /** @return list<array<string, mixed>> */
    public static function of(Issue $issue): array
    {
        return IssueQuestion::query()->where('issue_id', $issue->id)
            ->with(['askedBy:id,name,is_agent', 'answeredBy:id,name'])->orderBy('position')->get()
            ->map(fn (IssueQuestion $q) => self::present($q))->all();
    }

    /** @return array<string, mixed> */
    public static function present(IssueQuestion $q): array
    {
        return [
            'id' => $q->id,
            'position' => $q->position,
            'text' => $q->body,
            'options' => $q->options ?? [],
            'asked_by' => $q->askedBy?->name,
            'asked_at' => $q->created_at?->toIso8601String(),
            'answer' => $q->answer,
            'answered_by' => $q->answeredBy?->name,
            'answered_at' => $q->answered_at?->toIso8601String(),
        ];
    }
}
