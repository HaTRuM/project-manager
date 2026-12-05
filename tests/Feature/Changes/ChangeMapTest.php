<?php

declare(strict_types=1);

use App\Mcp\Servers\AimsServer;
use App\Models\User;
use App\Modules\Changes\Jobs\SyncPullRequestFiles;
use App\Modules\Changes\Mcp\Tools\ChangesMap;
use App\Modules\Changes\Mcp\Tools\IssuesChanges;
use App\Modules\Changes\Models\PullRequestFile;
use App\Modules\Changes\Support\ChangeQueries;
use App\Modules\Changes\Support\PathClassifier;
use App\Modules\Integrations\Github\GithubAppService;
use App\Modules\Integrations\Github\GithubEventIngester;
use App\Modules\Integrations\Github\Models\GithubInstallation;
use App\Modules\Integrations\Github\Models\GithubLink;
use App\Modules\Integrations\Github\Models\GithubPullRequest;
use App\Modules\Integrations\Github\Models\GithubRepo;
use App\Modules\Issues\Models\Issue;
use App\Modules\Review\Support\ReviewService;
use App\Modules\Review\Support\Variants;
use App\Modules\Workspaces\Models\WorkspaceMember;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

if (! function_exists('mcpToolJson')) {
    function mcpToolJson(object $response): array
    {
        $method = new ReflectionMethod($response, 'content');
        $method->setAccessible(true);

        return json_decode(implode('', $method->invoke($response)), true) ?: [];
    }
}

function cmTool(string $tool, array $args = []): array
{
    return mcpToolJson(AimsServer::actingAs(test()->owner)->tool($tool, $args)->assertOk()->assertHasNoErrors());
}

/** A PR with these files, linked to $issue, already synced. */
function cmPr(Issue $issue, int $number, array $paths, string $state = 'open'): GithubPullRequest
{
    $pr = GithubPullRequest::query()->create([
        'repo_id' => test()->repo->id, 'github_id' => 1000 + $number, 'node_id' => "PR_{$number}", 'number' => $number,
        'title' => "PR {$number}", 'state' => $state, 'merged' => $state === 'merged', 'html_url' => "https://github.com/acme/app/pull/{$number}",
        'opened_at' => now()->subDay(), 'merged_at' => $state === 'merged' ? now() : null, 'head_sha' => "sha{$number}",
    ]);
    if ($state === 'merged') {
        $pr->forceFill(['state' => 'closed'])->save();
    }
    foreach ($paths as $p) {
        PullRequestFile::query()->create([
            'pull_request_id' => $pr->id, 'path' => $p, 'path_hash' => sha1(test()->repo->id.':'.$p),
            'module' => PathClassifier::module($p), 'status' => 'modified', 'additions' => 3, 'deletions' => 1,
            'is_test' => PathClassifier::isTest($p), 'is_noise' => PathClassifier::isNoise($p),
        ]);
    }
    $pr->forceFill(['files_synced_at' => now(), 'files_synced_sha' => $pr->head_sha])->save();
    GithubLink::query()->create(['source_type' => 'pull_request', 'source_id' => $pr->id, 'linkable_type' => Issue::class, 'linkable_id' => $issue->id]);

    return $pr;
}

beforeEach(function () {
    $this->f = makeWorkspaceFixture();
    $this->ws = $this->f['workspace'];
    $this->owner = $this->f['user'];
    $this->installation = GithubInstallation::factory()->create(['workspace_id' => $this->ws->id, 'installation_id' => '4242']);
    $this->repo = GithubRepo::query()->create(['installation_id' => $this->installation->id, 'github_id' => 77, 'full_name' => 'acme/app', 'default_branch' => 'master']);
    $this->a = makeIssue($this->f['team'], $this->ws, $this->f['states']['In Progress'], ['title' => 'Reservas']);
    $this->b = makeIssue($this->f['team'], $this->ws, $this->f['states']['In Progress'], ['title' => 'Agenda']);
});

it('classifies paths into modules, tests and noise', function (string $path, string $module, bool $test, bool $noise) {
    expect(PathClassifier::module($path))->toBe($module)
        ->and(PathClassifier::isTest($path))->toBe($test)
        ->and(PathClassifier::isNoise($path))->toBe($noise);
})->with([
    ['app/Modules/Issues/Models/Issue.php', 'Issues', false, false],
    ['tests/Feature/Agents/AgentsTest.php', 'Agents', true, false],
    ['tests/Feature/IssueTest.php', 'tests/Feature', true, false],
    ['resources/js/pages/decide/Index.vue', 'resources/js', false, false],
    ['src/components/Button.spec.ts', 'src/components', true, false],
    ['composer.lock', '(raíz)', false, true],
    ['public/build/assets/app.js', 'public/build', false, true],
    ['resources/js/routes/index.ts', 'resources/js', false, true],
]);

it('syncs a PR files from GitHub when it gets new commits, not on every event', function () {
    Cache::put('gh:install:4242', 'tok', 600);
    Http::fake([
        'api.github.com/repos/acme/app/pulls/5/files*' => Http::response([
            ['filename' => 'app/Modules/Issues/Models/Issue.php', 'status' => 'modified', 'additions' => 10, 'deletions' => 2],
            ['filename' => 'tests/Feature/IssueTest.php', 'status' => 'added', 'additions' => 30, 'deletions' => 0],
            ['filename' => 'composer.lock', 'status' => 'modified', 'additions' => 300, 'deletions' => 200],
            ['filename' => 'app/New.php', 'previous_filename' => 'app/Old.php', 'status' => 'renamed'],
        ]),
    ]);
    $payload = ['id' => 9005, 'node_id' => 'N5', 'number' => 5, 'title' => 'x', 'state' => 'open', 'head' => ['ref' => 'eng-1-x', 'sha' => 'aaa'], 'base' => ['ref' => 'master']];

    Queue::fake();
    $pr = app(GithubEventIngester::class)->upsertPullRequestFromApi($this->repo, $payload);
    Queue::assertPushed(SyncPullRequestFiles::class, 1);

    (new SyncPullRequestFiles($pr->id))->handle(app(GithubAppService::class));
    $files = PullRequestFile::query()->where('pull_request_id', $pr->id)->get()->keyBy('path');
    expect($files)->toHaveCount(4)
        ->and($files['app/Modules/Issues/Models/Issue.php']->module)->toBe('Issues')
        ->and($files['tests/Feature/IssueTest.php']->is_test)->toBeTrue()
        ->and($files['composer.lock']->is_noise)->toBeTrue()
        ->and($files['app/New.php']->previous_path)->toBe('app/Old.php');

    // Same head sha (a label, a comment…): nothing to re-read.
    Queue::fake();
    app(GithubEventIngester::class)->upsertPullRequestFromApi($this->repo, $payload + ['labels' => [['name' => 'x']]]);
    Queue::assertNothingPushed();

    // New commits: re-read, replacing rows.
    app(GithubEventIngester::class)->upsertPullRequestFromApi($this->repo, array_replace($payload, ['head' => ['ref' => 'eng-1-x', 'sha' => 'bbb']]));
    Queue::assertPushed(SyncPullRequestFiles::class, 1);
});

it('tells what an issue touched, flags untested code and finds collisions', function () {
    cmPr($this->a, 1, ['app/Modules/Issues/Models/Issue.php', 'resources/js/pages/issues/Show.vue', 'composer.lock']);
    cmPr($this->b, 2, ['app/Modules/Issues/Models/Issue.php', 'tests/Feature/AgendaTest.php', 'composer.lock']);

    $body = cmTool(IssuesChanges::class, ['identifier' => $this->a->identifier()]);

    expect($body['files'])->toBe(2) // the lockfile is noise
        ->and(array_column($body['modules'], 'module'))->toContain('Issues')
        ->and($body['untested'])->toBeTrue()
        ->and($body['collisions'])->toHaveCount(1)
        ->and($body['collisions'][0]['files'])->toBe(['app/Modules/Issues/Models/Issue.php'])
        ->and($body['collisions'][0]['issues'][0]['identifier'])->toBe($this->b->identifier())
        ->and($body['summary'])->toContain('Choca con 1');

    expect(cmTool(IssuesChanges::class, ['identifier' => $this->b->identifier()])['untested'])->toBeFalse();
});

it('does not count variants of the same intent as collisions', function () {
    $made = app(Variants::class)->create($this->a, $this->owner, 2, [], null);
    cmPr($made[0], 11, ['app/Modules/Issues/Models/Issue.php']);
    cmPr($made[1], 12, ['app/Modules/Issues/Models/Issue.php']);

    expect(ChangeQueries::forIssue($made[0], $this->ws)['collisions'])->toBe([])
        ->and(ChangeQueries::map($this->ws)['collisions'])->toBe([]);
});

it('maps activity by module and open collisions for the workspace', function () {
    cmPr($this->a, 1, ['app/Modules/Issues/A.php']);
    cmPr($this->b, 2, ['app/Modules/Issues/A.php', 'app/Modules/Clients/B.php']);
    cmPr($this->b, 3, ['app/Modules/Clients/C.php'], 'merged');

    $m = cmTool(ChangesMap::class);

    expect($m['prs'])->toMatchArray(['total' => 3, 'open' => 2])
        ->and(collect($m['modules'])->firstWhere('module', 'Clients')['prs'])->toBe(2)
        ->and($m['collisions'])->toHaveCount(1)
        ->and($m['collisions'][0]['count'])->toBe(1);
});

it('flags a PR as untested only when it touches no test anywhere', function () {
    cmPr($this->a, 1, ['app/Modules/Issues/A.php', 'tests/Feature/Issues/ATest.php']);
    cmPr($this->b, 2, ['resources/js/pages/x.vue', 'tests/Feature/XTest.php']);
    cmPr($this->b, 3, ['app/Modules/Clients/C.php']);

    $mods = collect(ChangeQueries::map($this->ws)['modules'])->keyBy('module');

    expect($mods['Issues']['untested_prs'])->toBe(0)
        ->and($mods['Issues']['test_share'])->toEqual(50)
        ->and($mods['resources/js']['untested_prs'])->toBe(0)
        ->and($mods['Clients']['untested_prs'])->toBe(1);
});

it('never shows another workspace PRs', function () {
    $other = makeWorkspaceFixture();
    $inst = GithubInstallation::factory()->create(['workspace_id' => $other['workspace']->id]);
    $repo = GithubRepo::query()->create(['installation_id' => $inst->id, 'github_id' => 88, 'full_name' => 'evil/app']);
    $theirIssue = makeIssue($other['team'], $other['workspace'], $other['states']['Todo']);
    $pr = GithubPullRequest::query()->create(['repo_id' => $repo->id, 'github_id' => 5555, 'number' => 9, 'title' => 'theirs', 'state' => 'open', 'files_synced_at' => now()]);
    PullRequestFile::query()->create(['pull_request_id' => $pr->id, 'path' => 'app/Modules/Issues/A.php', 'path_hash' => sha1($this->repo->id.':app/Modules/Issues/A.php'), 'module' => 'Issues', 'status' => 'modified']);
    GithubLink::query()->create(['source_type' => 'pull_request', 'source_id' => $pr->id, 'linkable_type' => Issue::class, 'linkable_id' => $theirIssue->id]);
    app()->instance('current.workspace', $this->ws);
    cmPr($this->a, 1, ['app/Modules/Issues/A.php']);

    expect(ChangeQueries::forIssue($this->a, $this->ws)['collisions'])->toBe([])
        ->and(ChangeQueries::map($this->ws)['prs']['total'])->toBe(1);
});

it('says GitHub is not connected instead of showing an empty map', function () {
    $this->installation->delete();

    expect(cmTool(ChangesMap::class)['summary'])->toContain('GitHub no está conectado');
});

it('shows what an issue touched on its page and on Para decidir', function () {
    cmPr($this->a, 1, ['app/Modules/Issues/A.php']);
    app(ReviewService::class)->submit($this->a, $this->owner, 'Hecho', null, []);

    $this->actingAs($this->owner)->get("/issues/{$this->a->identifier()}")->assertOk()
        ->assertInertia(fn ($p) => $p->where('changes.files', 1)->where('changes.untested', true));
    $this->actingAs($this->owner)->get("/issues/{$this->b->identifier()}")->assertOk()
        ->assertInertia(fn ($p) => $p->where('changes', null));
    $this->actingAs($this->owner)->get('/decide')->assertOk()
        ->assertInertia(fn ($p) => $p->where('reviews.0.changes.untested', true));
    $this->actingAs($this->owner)->get('/changes')->assertOk()
        ->assertInertia(fn ($p) => $p->component('changes/Index')->where('map.prs.total', 1));
});

it('keeps the change map to workspace members', function () {
    $guest = User::factory()->create();
    WorkspaceMember::query()->create(['workspace_id' => $this->ws->id, 'user_id' => $guest->id, 'role' => 'guest', 'joined_at' => now()]);
    cmPr($this->a, 1, ['app/Modules/Issues/A.php']);

    AimsServer::actingAs($guest)->tool(ChangesMap::class, ['workspace_slug' => $this->ws->slug])->assertHasErrors();
    AimsServer::actingAs($guest)->tool(IssuesChanges::class, ['workspace_slug' => $this->ws->slug, 'identifier' => $this->a->identifier()])->assertHasErrors();
    $this->actingAs($guest)->get('/changes')->assertRedirect('/map');
});
