<?php

declare(strict_types=1);

namespace App\Modules\Cycles\Support;

use App\Modules\Clients\Support\DevelopmentPlan;
use App\Modules\Cycles\Models\Cycle;
use App\Modules\Issues\Models\Issue;
use App\Modules\Teams\Models\Team;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Sprint cadence per team (length in weeks + ISO start weekday): computes
 * the next sprint's dates and closes sprints carrying unfinished work.
 */
final class SprintPlanner
{
    /** @return array{starts_at: CarbonInterface, ends_at: CarbonInterface} */
    public function nextDates(Team $team): array
    {
        $last = Cycle::query()->where('team_id', $team->id)->orderByDesc('ends_at')->first();
        $from = $last !== null
            ? $last->ends_at->copy()->addDay()->startOfDay()
            : now()->startOfDay();

        $weekday = max(1, min(7, (int) ($team->sprint_start_weekday ?: 1)));
        // Works with mutable and immutable dates (the app uses immutable).
        $start = $from->copy()->addDays(($weekday - $from->dayOfWeekIso + 7) % 7);

        $weeks = max(1, (int) ($team->sprint_length_weeks ?: 2));

        return ['starts_at' => $start, 'ends_at' => $start->copy()->addWeeks($weeks)->subDay()];
    }

    public function createNext(Team $team): Cycle
    {
        return DB::transaction(function () use ($team): Cycle {
            $number = (int) Cycle::query()->where('team_id', $team->id)->max('number') + 1;
            $dates = $this->nextDates($team);

            return Cycle::query()->create([
                'team_id' => $team->id,
                'name' => 'Sprint '.$number,
                'number' => $number,
                'starts_at' => $dates['starts_at'],
                'ends_at' => $dates['ends_at'],
            ]);
        });
    }

    /**
     * Closes the sprint. Unfinished tasks (not completed/canceled) move to
     * the next sprint (created from the team cadence if none follows) or
     * back to the backlog. Tasks blocked by an offer package dependency
     * always go to the backlog: they may not enter a sprint.
     *
     * @return array{moved: int, to_backlog: int, next: Cycle|null}
     */
    public function close(Cycle $cycle, string $carryTo): array
    {
        return DB::transaction(function () use ($cycle, $carryTo): array {
            $unfinished = Issue::query()
                ->where('cycle_id', $cycle->id)
                ->whereHas('workflowState', fn ($q) => $q->whereNotIn('type', ['completed', 'canceled']))
                ->get();

            $next = null;
            if ($carryTo === 'next' && $unfinished->isNotEmpty()) {
                $next = Cycle::query()
                    ->where('team_id', $cycle->team_id)
                    ->where('starts_at', '>', $cycle->starts_at)
                    ->whereNull('completed_at')
                    ->orderBy('starts_at')
                    ->first() ?? $this->createNext($cycle->team);
            }

            $plan = app(DevelopmentPlan::class);
            $moved = 0;
            $toBacklog = 0;
            foreach ($unfinished as $issue) {
                $target = $next !== null && $plan->blockerFor($issue) === null ? $next->id : null;
                $issue->forceFill(['cycle_id' => $target])->save();
                $target === null ? $toBacklog++ : $moved++;
            }

            $cycle->forceFill(['completed_at' => now()])->save();

            return ['moved' => $moved, 'to_backlog' => $toBacklog, 'next' => $next];
        });
    }
}
