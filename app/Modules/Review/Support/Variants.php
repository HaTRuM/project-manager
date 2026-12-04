<?php

declare(strict_types=1);

namespace App\Modules\Review\Support;

use App\Models\User;
use App\Modules\Issues\Models\Issue;
use App\Modules\Issues\Models\IssueActivity;
use App\Modules\Issues\Support\IssueActivityRecorder;
use App\Modules\Review\Models\Decision;
use App\Modules\Review\Models\Delivery;
use App\Modules\Teams\Models\Team;
use App\Modules\Teams\Models\WorkflowState;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * "Build three and decide with something real in front of you." Variants
 * are sub-issues of the intent (A, B, C…) with its criteria; each is
 * delivered like any issue. Deciding records which one won and why, closes
 * the intent and cancels the others — their deliveries and media stay, as
 * part of the record.
 */
final class Variants
{
    /**
     * @param  list<int|null>  $assigneeIds  one per variant (null = unassigned)
     * @return Collection<int, Issue>
     */
    public function create(Issue $intent, User $by, int $count, array $assigneeIds, ?string $brief): Collection
    {
        if ($intent->variant_label !== null) {
            throw ValidationException::withMessages(['variants' => 'Una variante no puede tener variantes; créalas sobre la intención.']);
        }
        $count = max(2, min(5, $count));
        $existing = Issue::query()->where('parent_issue_id', $intent->id)->whereNotNull('variant_label')->pluck('variant_label')->all();
        $letters = array_values(array_diff(range('A', 'Z'), $existing));
        $criteria = array_column(Criteria::of($intent), 'text');
        $state = WorkflowState::query()->where('team_id', $intent->team_id)->where('type', 'unstarted')->orderBy('position')->first()
            ?? WorkflowState::query()->where('team_id', $intent->team_id)->orderBy('position')->firstOrFail();

        return DB::transaction(function () use ($intent, $by, $count, $assigneeIds, $brief, $letters, $criteria, $state): Collection {
            $made = collect();
            for ($i = 0; $i < $count; $i++) {
                $team = Team::query()->lockForUpdate()->findOrFail($intent->team_id);
                $team->increment('issue_counter');
                $letter = $letters[$i];
                $variant = Issue::query()->create([
                    'workspace_id' => $intent->workspace_id,
                    'team_id' => $intent->team_id,
                    'project_id' => $intent->project_id,
                    'parent_issue_id' => $intent->id,
                    'variant_label' => $letter,
                    'number' => $team->fresh()->issue_counter,
                    'title' => "{$intent->title} · variante {$letter}",
                    'description' => "Variante {$letter} de ".$intent->identifier().'. Haz tu propia versión, distinta de las demás; '
                        .'se elegirá una viéndolas funcionar.'.($brief ? "\n\n{$brief}" : '')."\n\n---\n\n".(string) $intent->description,
                    'workflow_state_id' => $state->id,
                    'priority' => $intent->priority?->value ?? 0,
                    'appetite' => $intent->appetite,
                    'assignee_user_id' => $assigneeIds[$i] ?? null,
                    'creator_user_id' => $by->id,
                    'sort_order' => $i,
                ]);
                if ($criteria !== []) {
                    Criteria::replace($variant, $criteria);
                }
                app(IssueActivityRecorder::class)->created($variant, $by->id);
                if ($variant->assignee_user_id !== null) {
                    // Same row a manual assignment writes: wakes an agent's webhook.
                    IssueActivity::query()->create([
                        'issue_id' => $variant->id, 'actor_user_id' => $by->id, 'kind' => 'assigned',
                        'payload' => ['user_id' => $variant->assignee_user_id, 'user_name' => User::query()->find($variant->assignee_user_id)?->name],
                        'occurred_at' => now(),
                    ]);
                }
                $made->push($variant);
            }

            return $made;
        });
    }

    public function decide(Issue $intent, Issue $winner, User $by, string $rationale): Decision
    {
        if ($winner->parent_issue_id !== $intent->id || $winner->variant_label === null) {
            throw ValidationException::withMessages(['winner' => 'La ganadora tiene que ser una variante de esta intención.']);
        }
        $review = app(ReviewService::class);

        return DB::transaction(function () use ($intent, $winner, $by, $rationale, $review): Decision {
            $delivery = Delivery::query()->where('issue_id', $winner->id)
                ->whereIn('status', [Delivery::SUBMITTED, Delivery::APPROVED])->latest('id')->first();
            if ($delivery?->status === Delivery::SUBMITTED) {
                $review->approve($delivery, $by, "Elegida como variante ganadora: {$rationale}");
            } else {
                $review->moveTo($winner, 'completed', $by);
            }

            $losers = Issue::query()->where('parent_issue_id', $intent->id)->whereNotNull('variant_label')->whereKeyNot($winner->id)->get();
            foreach ($losers as $loser) {
                Delivery::query()->where('issue_id', $loser->id)->where('status', Delivery::SUBMITTED)
                    ->update(['status' => Delivery::SUPERSEDED, 'decided_by_user_id' => $by->id, 'decided_at' => now()]);
                $loser->forceFill(['in_review_since' => null])->saveQuietly();
                $review->moveTo($loser, 'canceled', $by);
            }

            $decision = Decision::query()->create([
                'issue_id' => $intent->id,
                'chosen_issue_id' => $winner->id,
                'chosen_delivery_id' => $delivery?->id,
                'rationale' => $rationale,
                'decided_by_user_id' => $by->id,
            ]);
            $review->moveTo($intent->fresh(), 'completed', $by);

            return $decision;
        });
    }

    /** @return array<string, mixed>|null the comparison of an intent's variants */
    public static function comparison(Issue $intent): ?array
    {
        $variants = Issue::query()->where('parent_issue_id', $intent->id)->whereNotNull('variant_label')
            ->with(['team:id,key', 'workflowState', 'assignee:id,name,is_agent'])->orderBy('variant_label')->get();
        if ($variants->isEmpty()) {
            return null;
        }
        $decision = Decision::query()->where('issue_id', $intent->id)->latest('id')->with('decider:id,name')->first();

        return [
            'decision' => $decision ? [
                'chosen' => $variants->firstWhere('id', $decision->chosen_issue_id)?->variant_label,
                'rationale' => $decision->rationale,
                'by' => $decision->decider?->name,
                'at' => $decision->created_at?->toIso8601String(),
            ] : null,
            'variants' => $variants->map(function (Issue $v): array {
                $d = Delivery::query()->where('issue_id', $v->id)->whereNot('status', Delivery::RETURNED)
                    ->with(['submitter', 'decider', 'media', 'issue'])->latest('id')->first();

                return [
                    'label' => $v->variant_label,
                    'identifier' => $v->identifier(),
                    'state' => $v->workflowState ? ['name' => $v->workflowState->name, 'type' => $v->workflowState->type, 'color' => $v->workflowState->color] : null,
                    'assignee' => $v->assignee ? ['name' => $v->assignee->name, 'is_agent' => (bool) $v->assignee->is_agent] : null,
                    'delivery' => $d ? DeliveryPresenter::present($d) : null,
                ];
            })->values()->all(),
        ];
    }
}
