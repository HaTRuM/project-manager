<?php

declare(strict_types=1);

namespace App\Modules\Clients\Support;

use App\Modules\Clients\Models\OfferPackage;
use App\Modules\Issues\Models\Issue;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Which accepted packages can be developed, and in what order.
 *
 * A package is `blocked` while any dependency is not accepted or not done;
 * `done` when every task, its historias' included, is completed or canceled; otherwise `ready` (or
 * `in_progress` once a task has started). Order: dependencies first
 * (topological), then the team's dev_priority, then offer order.
 */
final class DevelopmentPlan
{
    /** @return Collection<int, array<string, mixed>> */
    public function forWorkspace(Workspace $workspace): Collection
    {
        $accepted = OfferPackage::query()
            ->where('status', OfferPackage::ACCEPTED)
            ->whereHas('offer', fn ($q) => $q->withoutGlobalScopes()->where('workspace_id', $workspace->id))
            ->with(['offer' => fn ($q) => $q->withoutGlobalScopes()->with(['client' => fn ($c) => $c->withoutGlobalScopes()]), 'dependencies'])
            ->get();

        $progress = $this->progress($accepted->pluck('id')->merge($accepted->flatMap->dependencies->pluck('id'))->unique()->all());

        $rows = $accepted->map(function (OfferPackage $p) use ($progress): array {
            $blockers = $p->dependencies
                ->filter(fn (OfferPackage $d) => $d->status !== OfferPackage::ACCEPTED || ! ($progress[$d->id]['done'] ?? false))
                ->map(fn (OfferPackage $d) => ['id' => $d->id, 'title' => $d->title, 'status' => $d->status])
                ->values();
            $pr = $progress[$p->id] ?? ['total' => 0, 'completed' => 0, 'started' => 0, 'done' => false];

            $status = match (true) {
                $pr['done'] => 'done',
                $blockers->isNotEmpty() => 'blocked',
                $pr['started'] > 0 || $pr['completed'] > 0 => 'in_progress',
                default => 'ready',
            };

            return [
                'id' => $p->id,
                'title' => $p->title,
                'price_cents' => $p->price_cents,
                'lead_time_days' => $p->lead_time_days,
                'dev_priority' => $p->dev_priority,
                'position' => $p->position,
                'offer' => ['id' => $p->offer->id, 'number' => $p->offer->number, 'title' => $p->offer->title],
                'client' => $p->offer->client?->displayName(),
                'status' => $status,
                'blocked_by' => $blockers->all(),
                'progress' => ['total' => $pr['total'], 'completed' => $pr['completed']],
                'depends_on' => $p->dependencies->pluck('id')->all(),
            ];
        });

        return $this->topological($rows);
    }

    /** The accepted package that currently blocks this issue, if any. */
    public function blockerFor(Issue $issue): ?OfferPackage
    {
        $packages = OfferPackage::query()
            ->where('status', OfferPackage::ACCEPTED)
            ->whereIn('id', PackageCoverage::packageIdsOf($issue->id))
            ->with('dependencies')
            ->get();

        foreach ($packages as $p) {
            $progress = $this->progress($p->dependencies->pluck('id')->all());
            foreach ($p->dependencies as $d) {
                if ($d->status !== OfferPackage::ACCEPTED || ! ($progress[$d->id]['done'] ?? false)) {
                    return $d;
                }
            }
        }

        return null;
    }

    /**
     * @param  list<int>  $packageIds
     * @return array<int, array{total:int, completed:int, started:int, done:bool}>
     */
    private function progress(array $packageIds): array
    {
        if ($packageIds === []) {
            return [];
        }

        $out = [];
        foreach (OfferPackage::query()->whereIn('id', $packageIds)->get() as $p) {
            $types = DB::table('issues')
                ->join('workflow_states', 'workflow_states.id', '=', 'issues.workflow_state_id')
                ->whereIn('issues.id', PackageCoverage::leafIds($p))
                ->pluck('workflow_states.type');
            if ($types->isEmpty()) {
                continue;
            }
            $count = fn (string ...$t): int => $types->filter(fn (string $type): bool => in_array($type, $t, true))->count();
            $out[$p->id] = [
                'total' => $types->count(),
                'completed' => $count('completed'),
                'started' => $count('started'),
                'done' => $count('completed', 'canceled') === $types->count(),
            ];
        }

        return $out;
    }

    /**
     * Kahn's algorithm over the accepted packages, picking the next ready
     * package by dev_priority (nulls last), then offer position.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return Collection<int, array<string, mixed>>
     */
    private function topological(Collection $rows): Collection
    {
        $byId = $rows->keyBy('id');
        $pending = $rows->mapWithKeys(fn ($r) => [$r['id'] => array_values(array_filter($r['depends_on'], fn ($d) => $byId->has($d)))])->all();
        $rank = fn ($r) => [$r['dev_priority'] ?? PHP_INT_MAX, $r['offer']['number'], $r['position'], $r['id']];

        $out = collect();
        while ($pending !== []) {
            $ready = array_keys(array_filter($pending, fn ($deps) => $deps === []));
            if ($ready === []) { // defensive: cycles are prevented on save
                $ready = array_keys($pending);
            }
            usort($ready, fn ($a, $b) => $rank($byId[$a]) <=> $rank($byId[$b]));
            $next = $ready[0];
            $out->push($byId[$next]);
            unset($pending[$next]);
            foreach ($pending as $id => $deps) {
                $pending[$id] = array_values(array_diff($deps, [$next]));
            }
        }

        return $out->values();
    }
}
