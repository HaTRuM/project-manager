<?php

declare(strict_types=1);

namespace App\Modules\Clients\Support;

use App\Modules\Clients\Models\Offer;
use App\Modules\Clients\Models\OfferPackage;
use App\Modules\Issues\Models\Issue;
use App\Modules\Issues\Support\WorkTree;
use Illuminate\Support\Collection;

/**
 * A package told as historias instead of a list of tasks. Whole stories come
 * with all their tasks; tasks picked one by one are grouped under the story
 * they belong to, saying how many of its tasks are in.
 */
final class PackageContents
{
    private readonly WorkTree $tree;

    public function __construct(private readonly Offer $offer)
    {
        $offer->loadMissing('packages.issues');
        $projects = $offer->packages->flatMap->issues->pluck('project_id')->filter()->unique();

        $this->tree = new WorkTree(WorkTree::presentable(Issue::query()->withoutGlobalScopes())
            ->where('workspace_id', $offer->workspace_id)
            ->whereIn('project_id', $projects)
            ->with(WorkTree::relations())
            ->orderBy('sort_order')->orderBy('number')->get());
    }

    public function tree(): WorkTree
    {
        return $this->tree;
    }

    /**
     * @return array{
     *   stories: list<array{issue: Issue, area: ?string, whole: bool, of: int, tasks: Collection<int, Issue>}>,
     *   tasks: Collection<int, Issue>,
     * } `of` is how many tasks the story has in all; `tasks` outside are loose ones.
     */
    public function of(OfferPackage $package): array
    {
        $elsewhere = PackageCoverage::attachedElsewhere($package->id, (int) $this->offer->client_id);
        $attached = $package->issues->whereNull('deleted_at');
        $stories = [];
        $loose = collect();

        $add = function (Issue $story, Collection $tasks, bool $whole) use (&$stories): void {
            $before = $stories[$story->id] ?? null;
            $stories[$story->id] = [
                'issue' => $story,
                'area' => $this->tree->parent($story)?->title,
                'whole' => $whole || ($before['whole'] ?? false),
                'of' => $this->ownTasks($story)->count(),
                'tasks' => ($before['tasks'] ?? collect())->merge($tasks)->unique('id')->values(),
            ];
        };

        $expand = function (Issue $issue, bool $direct) use (&$expand, $add, $loose, $elsewhere): void {
            if (! $direct && isset($elsewhere[$issue->id])) {
                return;
            }
            if ($this->tree->isTask($issue)) {
                $parent = $this->tree->parent($issue);
                $parent === null ? $loose->push($issue) : $add($parent, collect([$issue]), false);

                return;
            }
            if ($this->tree->isStory($issue)) {
                $add($issue, $this->tree->children($issue)->reject(fn (Issue $t): bool => isset($elsewhere[$t->id])), true);

                return;
            }
            $this->tree->children($issue)->each(fn (Issue $c) => $expand($c, false));
        };

        foreach ($attached as $issue) {
            // Archived work is out of the tree, but what was put in stays.
            $known = $this->tree->find($issue->id);
            $known === null ? $loose->push($issue->loadMissing(WorkTree::relations())) : $expand($known, true);
        }

        return ['stories' => array_values($stories), 'tasks' => $loose->unique('id')->values()];
    }

    /**
     * What the client will accept, as it reads today.
     *
     * @return array{stories: list<array<string, mixed>>, tasks: list<array{id: int, title: string}>}
     */
    public function freeze(OfferPackage $package): array
    {
        $row = fn (Issue $i): array => ['id' => $i->id, 'title' => $i->title];
        $contents = $this->of($package);

        return [
            'stories' => array_map(fn (array $s): array => $row($s['issue']) + [
                'summary' => $s['issue']->client_summary,
                'area' => $s['area'],
                'whole' => $s['whole'],
                'of' => $s['of'],
                'tasks' => $s['tasks']->map($row)->values()->all(),
            ], $contents['stories']),
            'tasks' => $contents['tasks']->map($row)->values()->all(),
        ];
    }

    /**
     * For the team's offer page: same stories, with what they can act on.
     *
     * @return array{stories: list<array<string, mixed>>, tasks: list<array<string, mixed>>}
     */
    public function forTeam(OfferPackage $package): array
    {
        $attached = $package->issues->pluck('id')->all();
        $row = fn (Issue $i): array => [
            'id' => $i->id,
            'identifier' => $i->identifier(),
            'title' => $i->title,
            'state' => $i->workflowState?->only(['type', 'color', 'name']),
            'attached' => in_array($i->id, $attached, true),
        ];
        $contents = $this->of($package);

        return [
            'stories' => array_map(fn (array $s): array => $row($s['issue']) + [
                'summary' => $s['issue']->client_summary,
                'area' => $s['area'],
                'whole' => $s['whole'],
                'of' => $s['of'],
                // "Incluir entera": only a story, and only if no other package has part of it.
                'can_include' => ! $s['whole'] && $this->tree->isStory($s['issue'])
                    && PackageCoverage::conflicts($package, [$s['issue']->id]) === [],
                'progress' => WorkTree::progress($this->measured($s['issue'], $s['tasks'], $s['whole'])),
                'tasks' => $s['tasks']->map($row)->values()->all(),
            ], $contents['stories']),
            'tasks' => $contents['tasks']->map($row)->values()->all(),
        ];
    }

    /**
     * For the client, once sent: titles and summary as they were frozen,
     * progress as it goes. Offers sent before stories existed show their
     * tasks as loose ones.
     *
     * @return array{stories: list<array<string, mixed>>, tasks: list<array<string, mixed>>}
     */
    public function forClient(OfferPackage $package): array
    {
        $s = $package->snapshot ?? [];
        $frozen = fn (array $tasks): Collection => collect($tasks)->map(fn (array $t): array => [
            'title' => $t['title'],
            'state' => PortalPresenter::state($this->tree->find((int) $t['id'])),
            'issue' => $this->tree->find((int) $t['id']),
        ]);
        $public = fn (Collection $tasks): array => $tasks->map(fn (array $t): array => ['title' => $t['title'], 'state' => $t['state']])->values()->all();
        $elsewhere = PackageCoverage::attachedElsewhere($package->id, (int) $this->offer->client_id);

        $stories = array_map(function (array $story) use ($frozen, $public, $elsewhere): array {
            $tasks = $frozen($story['tasks']);
            $live = $this->tree->find((int) $story['id']);
            if ($story['whole'] && $live !== null) {
                // Tasks added to the story after sending the offer.
                $known = array_column($story['tasks'], 'id');
                $tasks = $tasks->concat($this->tree->children($live)
                    ->reject(fn (Issue $t): bool => in_array($t->id, $known, true) || isset($elsewhere[$t->id]))
                    ->map(fn (Issue $t): array => ['title' => $t->title, 'state' => PortalPresenter::state($t), 'issue' => $t]));
            }
            $measured = $live === null ? $tasks->pluck('issue')->filter()
                : $this->measured($live, $tasks->pluck('issue')->filter()->values(), (bool) $story['whole']);

            return [
                'title' => $story['title'],
                'summary' => $story['summary'] ?? null,
                'area' => $story['area'] ?? null,
                'partial_of' => $story['whole'] || count($story['tasks']) >= $story['of'] ? null : $story['of'],
                'progress' => WorkTree::progress($measured->values()),
                'status' => PortalPresenter::status($measured->values()),
                'tasks' => $public($tasks),
            ];
        }, $s['stories'] ?? []);

        return [
            'stories' => $stories,
            'tasks' => $public($frozen(isset($s['stories']) ? ($s['tasks'] ?? []) : ($s['issues'] ?? []))),
        ];
    }

    /**
     * What counts for a story's progress here: whatever is at the bottom of
     * the tasks shown, or the story itself while it has none.
     *
     * @param  Collection<int, Issue>  $tasks
     * @return Collection<int, Issue>
     */
    private function measured(Issue $story, Collection $tasks, bool $whole): Collection
    {
        return $tasks->isEmpty() && $whole
            ? collect([$story])
            : $tasks->flatMap(fn (Issue $t): Collection => $this->tree->find($t->id) === null ? collect([$t]) : $this->tree->leaves($t))->unique('id')->values();
    }

    /** @return Collection<int, Issue> */
    private function ownTasks(Issue $group): Collection
    {
        return $this->tree->children($group)->filter(fn (Issue $c): bool => $this->tree->isTask($c));
    }
}
