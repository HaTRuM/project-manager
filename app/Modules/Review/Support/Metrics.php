<?php

declare(strict_types=1);

namespace App\Modules\Review\Support;

use App\Modules\Issues\Models\IssueActivity;
use App\Modules\Review\Models\Delivery;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Support\Carbon;

/**
 * What matters when building is cheap: how fast an intent becomes a
 * decision, how often work is right the first time, how many rounds it
 * takes, and what comes back after being done. No velocity, no points.
 */
final class Metrics
{
    /** @return array<string, mixed> */
    public static function for(Workspace $workspace, int $days = 30): array
    {
        $since = Carbon::now()->subDays($days);
        $decided = Delivery::query()
            ->whereIn('status', [Delivery::APPROVED, Delivery::RETURNED])
            ->whereHas('issue', fn ($q) => $q->where('workspace_id', $workspace->id))
            ->where('decided_at', '>=', $since)
            ->with('issue:id,created_at,assignee_user_id')
            ->orderBy('decided_at')
            ->get(['id', 'issue_id', 'status', 'decided_at', 'created_at', 'submitted_by_user_id']);

        $byIssue = $decided->groupBy('issue_id');
        $approvedIssues = $byIssue->filter(fn ($ds) => $ds->contains('status', Delivery::APPROVED));
        $firstPass = $approvedIssues->filter(fn ($ds) => $ds->first()->status === Delivery::APPROVED)->count();
        $returns = $approvedIssues->map(fn ($ds) => $ds->where('status', Delivery::RETURNED)->count());

        $hours = $approvedIssues->map(function ($ds) {
            $approved = $ds->firstWhere('status', Delivery::APPROVED);

            return $approved->issue?->created_at ? $approved->issue->created_at->diffInMinutes($approved->decided_at) / 60 : null;
        })->filter(fn ($h) => $h !== null)->sort()->values();

        $reopened = IssueActivity::query()
            ->where('kind', 'status_changed')
            ->where('occurred_at', '>=', $since)
            ->whereHas('issue', fn ($q) => $q->where('workspace_id', $workspace->id))
            ->get(['issue_id', 'payload'])
            ->filter(fn ($a) => ($a->payload['from']['type'] ?? null) === 'completed'
                && ! in_array($a->payload['to']['type'] ?? null, ['completed', 'canceled'], true))
            ->pluck('issue_id')->unique()->count();

        $approvedCount = $approvedIssues->count();

        return [
            'days' => $days,
            'approved' => $approvedCount,
            'first_pass_rate' => $approvedCount > 0 ? round($firstPass / $approvedCount * 100) : null,
            'avg_rounds' => $approvedCount > 0 ? round($returns->avg() + 1, 1) : null,
            'median_hours_to_decision' => $hours->count() >= 3 ? round($hours[intdiv($hours->count(), 2)], 1) : null,
            'reopened_after_done' => $reopened,
            'pending_review' => Delivery::query()->where('status', Delivery::SUBMITTED)
                ->whereHas('issue', fn ($q) => $q->where('workspace_id', $workspace->id)
                    ->whereHas('workflowState', fn ($s) => $s->whereNotIn('type', ['completed', 'canceled'])))->count(),
        ];
    }

    public static function sentence(array $m): string
    {
        if ($m['approved'] === 0) {
            return "En los últimos {$m['days']} días no se ha aprobado ninguna entrega. Pendientes de revisión: {$m['pending_review']}.";
        }

        return "Últimos {$m['days']} días: {$m['approved']} entregas aprobadas, {$m['first_pass_rate']}% a la primera, "
            ."{$m['avg_rounds']} vueltas de media, "
            .($m['median_hours_to_decision'] !== null ? "mediana de {$m['median_hours_to_decision']} h de la intención a la decisión, " : '')
            ."{$m['reopened_after_done']} reabiertas tras darse por hechas. Pendientes de revisión: {$m['pending_review']}.";
    }
}
