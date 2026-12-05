<?php

declare(strict_types=1);

namespace App\Modules\Changes\Support;

use App\Modules\Changes\Models\PullRequestFile;
use App\Modules\Integrations\Github\Models\GithubInstallation;
use App\Modules\Integrations\Github\Models\GithubLink;
use App\Modules\Integrations\Github\Models\GithubPullRequest;
use App\Modules\Integrations\Github\Models\GithubRepo;
use App\Modules\Issues\Models\Issue;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Reads the change map: what an issue's pull requests touched, which open
 * branches step on each other, and where the code is moving. Everything is
 * derived from GitHub; nobody draws anything. Always scoped to a workspace
 * through repo → installation.
 */
final class ChangeQueries
{
    /** @return array{connected: bool, repos: int} */
    public static function status(Workspace $ws): array
    {
        $installations = GithubInstallation::query()->where('workspace_id', $ws->id)->whereNull('suspended_at')->pluck('id');

        return [
            'connected' => $installations->isNotEmpty(),
            'repos' => $installations->isEmpty() ? 0
                : GithubRepo::query()->whereIn('installation_id', $installations)->count(),
        ];
    }

    /** Pull requests of the workspace. */
    public static function prs(Workspace $ws)
    {
        return GithubPullRequest::query()->whereHas('repo.installation', fn ($q) => $q->where('workspace_id', $ws->id));
    }

    /** @return list<int> PR ids linked to these issues */
    public static function prIdsForIssues(array $issueIds): array
    {
        return GithubLink::query()
            ->where('source_type', 'pull_request')
            ->where('linkable_type', Issue::class)
            ->whereIn('linkable_id', $issueIds)
            ->pluck('source_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /** @return array<int, list<array{identifier: string, title: string}>> pr id => issues */
    public static function issuesForPrs(array $prIds): array
    {
        $links = GithubLink::query()
            ->where('source_type', 'pull_request')
            ->where('linkable_type', Issue::class)
            ->whereIn('source_id', $prIds)
            ->get(['source_id', 'linkable_id']);
        $issues = Issue::query()->whereIn('id', $links->pluck('linkable_id'))->with('team:id,key')->get()->keyBy('id');

        $out = [];
        foreach ($links as $l) {
            $i = $issues->get($l->linkable_id);
            if ($i !== null) {
                $out[(int) $l->source_id][] = ['identifier' => $i->identifier(), 'title' => $i->title];
            }
        }

        return $out;
    }

    /**
     * What an issue touched: its PRs, modules, tests and collisions with
     * other open work. Variants of the same intent are expected to touch the
     * same files, so they never count as collisions with each other.
     *
     * @return array<string, mixed>
     */
    public static function forIssue(Issue $issue, Workspace $ws): array
    {
        $prIds = self::prIdsForIssues([$issue->id]);
        $prs = GithubPullRequest::query()->whereIn('id', $prIds)
            ->whereHas('repo.installation', fn ($q) => $q->where('workspace_id', $ws->id))
            ->orderByDesc('opened_at')->get();
        $files = PullRequestFile::query()->whereIn('pull_request_id', $prs->pluck('id'))->get();
        $code = $files->where('is_noise', false);

        $modules = $code->groupBy('module')->map(fn (Collection $fs, string $m): array => [
            'module' => $m,
            'files' => $fs->pluck('path')->unique()->count(),
            'lines' => (int) $fs->sum(fn ($f) => $f->additions + $f->deletions),
            'tests' => $fs->where('is_test', true)->pluck('path')->unique()->count(),
        ])->sortByDesc('lines')->values();

        $tests = $code->where('is_test', true)->pluck('path')->unique()->values();
        $codeChanged = $code->where('is_test', false)->isNotEmpty();

        return [
            'prs' => $prs->map(fn (GithubPullRequest $p): array => [
                'number' => $p->number,
                'title' => $p->title,
                'url' => $p->html_url,
                'state' => $p->merged ? 'merged' : $p->state,
                'files_synced_at' => $p->files_synced_at?->toIso8601String(),
                'truncated' => (bool) $p->files_truncated,
            ])->values()->all(),
            'files' => $code->pluck('path')->unique()->count(),
            'lines' => (int) $code->sum(fn ($f) => $f->additions + $f->deletions),
            'modules' => $modules->all(),
            'tests' => $tests->take(30)->all(),
            'untested' => $codeChanged && $tests->isEmpty(),
            'collisions' => self::collisionsFor($issue, $ws, $prs->where('state', 'open')->pluck('id')->all()),
            'synced_at' => $prs->max('files_synced_at')?->toIso8601String(),
            'pending' => $prs->contains(fn ($p) => $p->files_synced_at === null),
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function collisionsFor(Issue $issue, Workspace $ws, array $ownOpenPrIds): array
    {
        if ($ownOpenPrIds === []) {
            return [];
        }
        $family = self::familyIds($issue);
        $excluded = self::prIdsForIssues($family);

        $mine = PullRequestFile::query()->whereIn('pull_request_id', $ownOpenPrIds)->where('is_noise', false)->pluck('path', 'path_hash');
        if ($mine->isEmpty()) {
            return [];
        }

        $theirs = PullRequestFile::query()
            ->whereIn('path_hash', $mine->keys())
            ->whereNotIn('pull_request_id', $excluded)
            ->whereIn('pull_request_id', self::prs($ws)->where('state', 'open')->select('id'))
            ->get(['pull_request_id', 'path']);

        $byPr = $theirs->groupBy('pull_request_id');
        $prs = GithubPullRequest::query()->whereIn('id', $byPr->keys())->get()->keyBy('id');
        $issues = self::issuesForPrs($byPr->keys()->all());

        return $byPr->map(fn (Collection $fs, $prId): array => [
            'pr' => ['number' => $prs[$prId]->number, 'title' => $prs[$prId]->title, 'url' => $prs[$prId]->html_url],
            'issues' => $issues[$prId] ?? [],
            'files' => $fs->pluck('path')->unique()->take(8)->values()->all(),
            'count' => $fs->pluck('path')->unique()->count(),
        ])->sortByDesc('count')->values()->all();
    }

    /** The issue plus its variant family (intent and sibling variants). */
    private static function familyIds(Issue $issue): array
    {
        $ids = [$issue->id];
        $intentId = $issue->variant_label !== null ? $issue->parent_issue_id : $issue->id;
        if ($intentId !== null) {
            $ids[] = $intentId;
            $ids = array_merge($ids, Issue::query()->where('parent_issue_id', $intentId)->whereNotNull('variant_label')->pluck('id')->all());
        }

        return array_values(array_unique(array_map('intval', $ids)));
    }

    /**
     * The workspace view: open collisions first, then activity by module.
     *
     * @return array<string, mixed>
     */
    public static function map(Workspace $ws, int $days = 30): array
    {
        $since = Carbon::now()->subDays($days);
        $prs = self::prs($ws)
            ->where(fn ($q) => $q->where('state', 'open')->orWhere('merged_at', '>=', $since)->orWhere('closed_at', '>=', $since))
            ->get(['id', 'number', 'title', 'html_url', 'state', 'merged', 'merged_at', 'opened_at', 'files_synced_at']);
        $files = PullRequestFile::query()->whereIn('pull_request_id', $prs->pluck('id'))->where('is_noise', false)->get();
        $issues = self::issuesForPrs($prs->pluck('id')->all());
        $prById = $prs->keyBy('id');

        // A PR is untested when it changes code and touches no test anywhere.
        $untested = $files->groupBy('pull_request_id')
            ->filter(fn (Collection $fs) => $fs->where('is_test', false)->isNotEmpty() && $fs->where('is_test', true)->isEmpty())
            ->keys()->map(fn ($id) => (int) $id)->all();

        $modules = $files->groupBy('module')->map(function (Collection $fs, string $m) use ($prById, $issues, $untested): array {
            $prIds = $fs->pluck('pull_request_id')->unique();
            $open = $prIds->filter(fn ($id) => $prById[$id]->state === 'open');
            $code = $fs->where('is_test', false);

            return [
                'module' => $m,
                'prs' => $prIds->count(),
                'open' => $open->count(),
                'files' => $fs->pluck('path')->unique()->count(),
                'lines' => (int) $fs->sum(fn ($f) => $f->additions + $f->deletions),
                'test_share' => $fs->count() > 0 ? round($fs->where('is_test', true)->count() / $fs->count() * 100) : 0,
                'untested_prs' => $prIds->filter(fn ($id) => in_array((int) $id, $untested, true)
                    && $code->where('pull_request_id', $id)->isNotEmpty())->count(),
                'issues' => $prIds->flatMap(fn ($id) => $issues[$id] ?? [])->unique('identifier')->take(6)->values()->all(),
                'last' => $prIds->map(fn ($id) => $prById[$id]->merged_at ?? $prById[$id]->opened_at)->filter()->max()?->toIso8601String(),
            ];
        })->sortByDesc('lines')->values();

        // Collisions: open PRs sharing files, excluding variants of one intent.
        $openIds = $prs->where('state', 'open')->pluck('id');
        $openFiles = $files->whereIn('pull_request_id', $openIds);
        $family = self::variantFamilies($issues);
        $pairs = [];
        foreach ($openFiles->groupBy('path_hash') as $sameFile) {
            $ids = $sameFile->pluck('pull_request_id')->unique()->sort()->values();
            for ($a = 0; $a < $ids->count(); $a++) {
                for ($b = $a + 1; $b < $ids->count(); $b++) {
                    [$x, $y] = [$ids[$a], $ids[$b]];
                    if (($family[$x] ?? null) !== null && ($family[$x] ?? null) === ($family[$y] ?? null)) {
                        continue;
                    }
                    $pairs["{$x}-{$y}"]['prs'] = [$x, $y];
                    $pairs["{$x}-{$y}"]['files'][] = $sameFile->first()->path;
                }
            }
        }
        $present = fn (int $id): array => [
            'number' => $prById[$id]->number, 'title' => $prById[$id]->title, 'url' => $prById[$id]->html_url,
            'issues' => $issues[$id] ?? [],
        ];
        $collisions = collect($pairs)->map(fn (array $p): array => [
            'a' => $present($p['prs'][0]), 'b' => $present($p['prs'][1]),
            'files' => array_slice(array_values(array_unique($p['files'])), 0, 8),
            'count' => count(array_unique($p['files'])),
        ])->sortByDesc('count')->values();

        return [
            'days' => $days,
            'status' => self::status($ws),
            'prs' => ['total' => $prs->count(), 'open' => $openIds->count(), 'pending' => $prs->whereNull('files_synced_at')->count()],
            'collisions' => $collisions->all(),
            'modules' => $modules->all(),
            'synced_at' => $prs->max('files_synced_at')?->toIso8601String(),
        ];
    }

    /** @return array<int, int> pr id => intent id, for PRs of variants */
    private static function variantFamilies(array $issuesByPr): array
    {
        $identifiers = collect($issuesByPr)->flatten(1)->pluck('identifier')->unique();
        if ($identifiers->isEmpty()) {
            return [];
        }
        $links = GithubLink::query()->where('source_type', 'pull_request')->where('linkable_type', Issue::class)
            ->whereIn('source_id', array_keys($issuesByPr))->get(['source_id', 'linkable_id']);
        $variants = Issue::query()->whereIn('id', $links->pluck('linkable_id'))->whereNotNull('variant_label')->pluck('parent_issue_id', 'id');

        $out = [];
        foreach ($links as $l) {
            if (isset($variants[$l->linkable_id])) {
                $out[(int) $l->source_id] = (int) $variants[$l->linkable_id];
            }
        }

        return $out;
    }
}
