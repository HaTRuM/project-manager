<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Integrations\Github\Models\GithubInstallation;
use App\Modules\Teams\Models\Team;
use App\Modules\Teams\Models\WorkflowState;
use App\Modules\Workspaces\Models\WorkspaceMember;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    $fix = makeWorkspaceFixture();
    $this->user = $fix['user'];
    $this->workspace = $fix['workspace'];
    $this->team = $fix['team'];
});

describe('GithubAppController::install', function () {
    it('redirects to the install url with a one-time nonce bound to the session', function () {
        config()->set('services.github_app.install_url', 'https://github.com/apps/example/installations/new');

        $response = $this->actingAs($this->user)
            ->withSession(['current_workspace_id' => $this->workspace->id])
            ->get(route('github-app.install'));

        $response->assertRedirect();
        $location = $response->headers->get('Location');
        expect($location)->toContain('github.com/apps/example/installations/new');
        expect($location)->not->toContain('state='.urlencode($this->workspace->slug));

        $pending = session('github_app_install_state');
        expect($pending['workspace_id'])->toBe($this->workspace->id);
        expect($location)->toContain('state='.$pending['nonce']);
    });

    it('refuses to start an install for a non-admin member', function () {
        $member = User::factory()->create();
        WorkspaceMember::query()->create([
            'workspace_id' => $this->workspace->id, 'user_id' => $member->id,
            'role' => 'member', 'joined_at' => now(),
        ]);

        $this->actingAs($member)
            ->withSession(['current_workspace_id' => $this->workspace->id])
            ->get(route('github-app.install'))
            ->assertRedirect('/workspace/github')
            ->assertSessionHasErrors('github_app');

        expect(session('github_app_install_state'))->toBeNull();
    });

    it('falls back to https://github.com/apps when no install url and no app name are configured', function () {
        config()->set('services.github_app.install_url', '');
        config()->set('services.github_app.app_name', '');

        $response = $this->actingAs($this->user)
            ->withSession(['current_workspace_id' => $this->workspace->id])
            ->get(route('github-app.install'));

        $response->assertRedirect();
        expect($response->headers->get('Location'))->toContain('github.com/apps');
    });
});

describe('GithubAppController::installCallback', function () {
    it('records the installation when the state matches and the linked GitHub user owns it', function () {
        fakeGithubApp([555 => ['id' => 555, 'account' => ['login' => 'marco', 'id' => 4242, 'type' => 'User']]]);
        $this->user->forceFill(['github_id' => '4242', 'github_login' => 'marco'])->save();

        $this->actingAs($this->user)
            ->withSession([
                'current_workspace_id' => $this->workspace->id,
                'github_app_install_state' => ['nonce' => 'n0nce', 'workspace_id' => $this->workspace->id],
            ])
            ->get('/gh/install/callback?installation_id=555&setup_action=install&state=n0nce')
            ->assertRedirect();

        expect(GithubInstallation::query()->where('installation_id', '555')->value('workspace_id'))
            ->toBe($this->workspace->id);
        expect(session('github_app_install_state'))->toBeNull();
    });

    it('refuses an installation owned by another GitHub user even with a valid nonce', function () {
        fakeGithubApp([555 => ['id' => 555, 'account' => ['login' => 'victim', 'id' => 1, 'type' => 'User']]]);
        $this->user->forceFill(['github_id' => '4242', 'github_login' => 'marco'])->save();

        $this->actingAs($this->user)
            ->withSession([
                'current_workspace_id' => $this->workspace->id,
                'github_app_install_state' => ['nonce' => 'n0nce', 'workspace_id' => $this->workspace->id],
            ])
            ->get('/gh/install/callback?installation_id=555&setup_action=install&state=n0nce')
            ->assertSessionHasErrors('github_app');

        expect(GithubInstallation::query()->where('installation_id', '555')->exists())->toBeFalse();
    });

    it('refuses a new installation when the user has not linked GitHub', function () {
        fakeGithubApp([555 => ['id' => 555, 'account' => ['login' => 'marco', 'id' => 4242, 'type' => 'User']]]);

        $this->actingAs($this->user)
            ->withSession([
                'current_workspace_id' => $this->workspace->id,
                'github_app_install_state' => ['nonce' => 'n0nce', 'workspace_id' => $this->workspace->id],
            ])
            ->get('/gh/install/callback?installation_id=555&state=n0nce')
            ->assertSessionHasErrors('github_app');

        expect(GithubInstallation::query()->where('installation_id', '555')->exists())->toBeFalse();
    });

    it('accepts an organization installation only for an org admin', function (string $role, int $memberId, bool $adopted) {
        fakeGithubApp(
            [600 => ['id' => 600, 'account' => ['login' => 'acme', 'id' => 9, 'type' => 'Organization']]],
            ['acme/marco' => ['state' => 'active', 'role' => $role, 'user' => ['login' => 'marco', 'id' => $memberId]]],
        );
        $this->user->forceFill(['github_id' => '4242', 'github_login' => 'marco'])->save();

        $this->actingAs($this->user)
            ->withSession([
                'current_workspace_id' => $this->workspace->id,
                'github_app_install_state' => ['nonce' => 'n0nce', 'workspace_id' => $this->workspace->id],
            ])
            ->get('/gh/install/callback?installation_id=600&state=n0nce');

        expect(GithubInstallation::query()->where('installation_id', '600')->exists())->toBe($adopted);
    })->with([
        'admin' => ['admin', 4242, true],
        'member' => ['member', 4242, false],
        'admin under a reused login' => ['admin', 5555, false],
    ]);

    it('ignores a workspace slug passed as state (no nonce in session)', function () {
        $this->actingAs($this->user)
            ->withSession(['current_workspace_id' => $this->workspace->id])
            ->get('/gh/install/callback?installation_id=556&state='.$this->workspace->slug)
            ->assertSessionHasErrors('github_app');

        expect(GithubInstallation::query()->where('installation_id', '556')->exists())->toBeFalse();
    });

    it('never moves an installation that belongs to another workspace', function () {
        $other = makeWorkspaceFixture();
        GithubInstallation::query()->create([
            'workspace_id' => $other['workspace']->id, 'installation_id' => '777',
            'account_login' => 'victim', 'account_type' => 'Organization', 'repository_selection' => 'all',
        ]);

        $this->actingAs($this->user)
            ->withSession([
                'current_workspace_id' => $this->workspace->id,
                'github_app_install_state' => ['nonce' => 'n0nce', 'workspace_id' => $this->workspace->id],
            ])
            ->get('/gh/install/callback?installation_id=777&state=n0nce')
            ->assertSessionHasErrors('github_app');

        expect(GithubInstallation::query()->where('installation_id', '777')->value('workspace_id'))
            ->toBe($other['workspace']->id);
    });

    it('accepts a stateless update for an installation the workspace already owns', function () {
        GithubInstallation::query()->create([
            'workspace_id' => $this->workspace->id, 'installation_id' => '888',
            'account_login' => 'me', 'account_type' => 'Organization', 'repository_selection' => 'all',
        ]);

        $this->actingAs($this->user)
            ->withSession(['current_workspace_id' => $this->workspace->id])
            ->get('/gh/install/callback?installation_id=888&setup_action=update')
            ->assertRedirect('/workspace/github?status=updated');
    });
});

describe('GithubAppController::reconcile', function () {
    it('is forbidden for non-admin members', function () {
        $member = User::factory()->create();
        WorkspaceMember::query()->create([
            'workspace_id' => $this->workspace->id, 'user_id' => $member->id,
            'role' => 'guest', 'joined_at' => now(),
        ]);

        $this->actingAs($member)
            ->withSession(['current_workspace_id' => $this->workspace->id])
            ->post('/gh/reconcile')
            ->assertSessionHasErrors('github_app');
    });

    it('adopts only installations the linked GitHub user owns and never touches other tenants', function () {
        $other = makeWorkspaceFixture();
        GithubInstallation::query()->create([
            'workspace_id' => $other['workspace']->id, 'installation_id' => '3',
            'account_login' => 'old', 'account_type' => 'User', 'repository_selection' => 'all',
        ]);
        fakeGithubApp([
            1 => ['id' => 1, 'account' => ['login' => 'marco', 'id' => 4242, 'type' => 'User'], 'repository_selection' => 'all'],
            2 => ['id' => 2, 'account' => ['login' => 'victim', 'id' => 7, 'type' => 'User'], 'repository_selection' => 'all'],
            3 => ['id' => 3, 'account' => ['login' => 'renamed', 'id' => 8, 'type' => 'User'], 'repository_selection' => 'all'],
        ]);
        $this->user->forceFill(['github_id' => '4242', 'github_login' => 'marco'])->save();

        $this->actingAs($this->user)
            ->withSession(['current_workspace_id' => $this->workspace->id])
            ->post('/gh/reconcile')
            ->assertRedirect('/workspace/github?status=reconciled&attached=1&refreshed=0');

        expect(GithubInstallation::query()->where('installation_id', '1')->value('workspace_id'))->toBe($this->workspace->id);
        expect(GithubInstallation::query()->where('installation_id', '2')->exists())->toBeFalse();
        expect(GithubInstallation::query()->where('installation_id', '3')->value('account_login'))->toBe('old');
    });
});

describe('GithubIntegrationSettingsController::show', function () {
    it("never shows another workspace's repo for a team with the same key", function () {
        $other = makeWorkspaceFixture();
        $other['team']->forceFill(['github_repo_full_name' => 'victim/secret-repo'])->save();

        $this->actingAs($this->user)
            ->withSession(['current_workspace_id' => $this->workspace->id])
            ->get('/workspace/github')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('teams.0.key', 'ENG')
                ->where('teams.0.repo_full_name', null));

        $this->team->forceFill(['github_repo_full_name' => 'mine/repo'])->save();

        $this->actingAs($this->user)
            ->withSession(['current_workspace_id' => $this->workspace->id])
            ->get('/workspace/github')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('teams.0.repo_full_name', 'mine/repo'));
    });
});

describe('GithubAppController::webhook signature verification', function () {
    it('rejects webhook without signature header', function () {
        config()->set('services.github_app.webhook_secret', 'secret');

        $response = $this->postJson(route('github-app.webhook'), ['action' => 'opened']);

        $response->assertStatus(401);
        expect($response->json('reason'))->toBe('invalid signature');
    });

    it('rejects webhook with bad signature', function () {
        config()->set('services.github_app.webhook_secret', 'secret');

        $body = json_encode(['action' => 'opened']);
        $response = $this->call(
            'POST',
            route('github-app.webhook'),
            [],
            [],
            [],
            [
                'HTTP_X-Hub-Signature-256' => 'sha256=deadbeef',
                'HTTP_X-GitHub-Event' => 'pull_request',
                'CONTENT_TYPE' => 'application/json',
            ],
            $body,
        );

        $response->assertStatus(401);
        $this->assertDatabaseCount('github_webhook_events', 0);
    });

    it('runs the handlers once for a re-delivered event', function () {
        config()->set('services.github_app.webhook_secret', 'secret');
        $install = GithubInstallation::factory()->create([
            'workspace_id' => $this->workspace->id,
            'installation_id' => '99002',
        ]);

        $body = json_encode(['action' => 'suspend', 'installation' => ['id' => 99002]]);
        $send = fn () => $this->call('POST', route('github-app.webhook'), [], [], [], [
            'HTTP_X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', $body, 'secret'),
            'HTTP_X-GitHub-Event' => 'installation',
            'HTTP_X-GitHub-Delivery' => 'delivery-1',
            'CONTENT_TYPE' => 'application/json',
        ], $body);

        $send()->assertOk();
        expect($install->fresh()->suspended_at)->not->toBeNull();

        // Unsuspended meanwhile: a replay of the old delivery must not
        // suspend it again.
        $install->refresh()->forceFill(['suspended_at' => null])->save();
        $send()->assertOk();

        expect($install->fresh()->suspended_at)->toBeNull();
        $this->assertDatabaseCount('github_webhook_events', 1);
    });

    it('accepts a valid HMAC signature and dispatches by event type', function () {
        config()->set('services.github_app.webhook_secret', 'super-secret');

        $body = json_encode(['zen' => 'Speak like a human.']);
        $signature = 'sha256='.hash_hmac('sha256', $body, 'super-secret');

        $response = $this->call(
            'POST',
            route('github-app.webhook'),
            [],
            [],
            [],
            [
                'HTTP_X-Hub-Signature-256' => $signature,
                'HTTP_X-GitHub-Event' => 'ping',
                'CONTENT_TYPE' => 'application/json',
            ],
            $body,
        );

        $response->assertOk();
        expect($response->json('ok'))->toBeTrue();
    });

    it('handles a pull_request event end-to-end and creates a linked PR', function () {
        config()->set('services.github_app.webhook_secret', 'secret');

        $install = GithubInstallation::factory()->create([
            'workspace_id' => $this->workspace->id,
            'installation_id' => '99001',
        ]);

        $issue = makeIssue($this->team, $this->workspace, makeWorkspaceFixtureState($this->workspace), []);
        $issue->forceFill(['git_branch_name' => 'feature/welcome'])->save();

        $payload = [
            'action' => 'opened',
            'installation' => ['id' => 99001],
            'pull_request' => [
                'number' => 5,
                'node_id' => 'PR_123',
                'title' => 'Welcome PR',
                'state' => 'open',
                'html_url' => 'https://github.com/example/repo/pull/5',
                'head' => ['ref' => 'feature/welcome'],
                'user' => ['login' => 'octocat'],
                'created_at' => now()->toIso8601String(),
            ],
        ];

        $body = json_encode($payload);
        $signature = 'sha256='.hash_hmac('sha256', $body, 'secret');

        $response = $this->call(
            'POST',
            route('github-app.webhook'),
            [],
            [],
            [],
            [
                'HTTP_X-Hub-Signature-256' => $signature,
                'HTTP_X-GitHub-Event' => 'pull_request',
                'CONTENT_TYPE' => 'application/json',
            ],
            $body,
        );

        $response->assertOk();
        $this->assertDatabaseHas('github_linked_pull_requests', [
            'installation_id' => $install->id,
            'pr_node_id' => 'PR_123',
            'issue_id' => $issue->id,
        ]);
    });
});

/**
 * Helper used inline for the integration test above — the existing
 * makeIssue() requires a state, so we reuse the fixture's first state.
 */
function makeWorkspaceFixtureState($workspace)
{
    return WorkflowState::query()
        ->whereIn('team_id', Team::query()
            ->where('workspace_id', $workspace->id)
            ->pluck('id'))
        ->orderBy('position')
        ->first();
}

/**
 * Configure the GitHub App with a throwaway RSA key and fake its API:
 * GET /app/installations[/{id}], installation tokens, org memberships
 * (keyed "org/login") and empty repo listings for the post-install sync.
 *
 * @param  array<int,array<string,mixed>>  $installations
 * @param  array<string,array<string,mixed>>  $memberships
 */
function fakeGithubApp(array $installations, array $memberships = []): void
{
    static $pem = null;
    if ($pem === null) {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);
    }
    config()->set('services.github_app.app_id', '123');
    config()->set('services.github_app.private_key', $pem);

    Http::fake(function (Request $request) use ($installations, $memberships) {
        $path = parse_url($request->url(), PHP_URL_PATH);
        if (preg_match('#^/app/installations/(\d+)/access_tokens$#', $path, $m) === 1) {
            return Http::response(['token' => 'tok-'.$m[1]], 201);
        }
        if (preg_match('#^/app/installations/(\d+)$#', $path, $m) === 1) {
            return isset($installations[(int) $m[1]])
                ? Http::response($installations[(int) $m[1]])
                : Http::response(['message' => 'Not Found'], 404);
        }
        if ($path === '/app/installations') {
            return Http::response(array_values($installations));
        }
        if (preg_match('#^/orgs/([^/]+)/memberships/([^/]+)$#', $path, $m) === 1) {
            $row = $memberships[$m[1].'/'.$m[2]] ?? null;

            return $row !== null ? Http::response($row) : Http::response(['message' => 'Not Found'], 404);
        }
        if ($path === '/installation/repositories') {
            return Http::response(['repositories' => []]);
        }

        return Http::response(['message' => 'unexpected '.$path], 500);
    });
}
