<?php

use App\Models\User;
use App\Modules\Clients\Models\Client;
use App\Modules\Clients\Models\Offer;
use App\Modules\Clients\Models\SupportWidget;
use App\Modules\Clients\Support\OfferSender;
use App\Modules\Issues\Models\Issue;
use App\Modules\Projects\Models\Project;
use App\Modules\Teams\Models\Team;
use App\Modules\Teams\Models\WorkflowState;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceMember;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| Vite stubbing and factory namespace resolution are configured in
| Tests\TestCase::setUp() so both Pest and PHPUnit class-style tests share
| the same setup.
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Unit');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions / Helpers
|--------------------------------------------------------------------------
*/

function something()
{
    // ..
}

/**
 * Build a complete workspace fixture: workspace, owner user (membership),
 * one team with the seven canonical workflow states, and bind it as the
 * current workspace in the container.
 *
 * @return array{workspace:Workspace,user:User,team:Team,states:array<string,WorkflowState>}
 */
function makeWorkspaceFixture(array $overrides = []): array
{
    $user = User::factory()->create($overrides['user'] ?? []);

    $workspace = Workspace::factory()->create(array_merge(
        ['owner_user_id' => $user->id],
        $overrides['workspace'] ?? [],
    ));

    WorkspaceMember::create([
        'workspace_id' => $workspace->id,
        'user_id' => $user->id,
        'role' => 'owner',
        'joined_at' => now(),
    ]);

    app()->instance('current.workspace', $workspace);

    $team = Team::factory()->create(array_merge(
        ['workspace_id' => $workspace->id, 'key' => 'ENG', 'name' => 'Engineering'],
        $overrides['team'] ?? [],
    ));

    $stateDefs = [
        ['name' => 'Triage', 'type' => 'triage', 'color' => '#94a3b8', 'position' => 0],
        ['name' => 'Backlog', 'type' => 'backlog', 'color' => '#64748b', 'position' => 1],
        ['name' => 'Todo', 'type' => 'unstarted', 'color' => '#475569', 'position' => 2],
        ['name' => 'In Progress', 'type' => 'started', 'color' => '#facc15', 'position' => 3],
        ['name' => 'Done', 'type' => 'completed', 'color' => '#10b981', 'position' => 4],
        ['name' => 'Canceled', 'type' => 'canceled', 'color' => '#ef4444', 'position' => 5],
    ];

    $states = [];
    foreach ($stateDefs as $def) {
        $states[$def['name']] = WorkflowState::create([
            'team_id' => $team->id,
            'name' => $def['name'],
            'type' => $def['type'],
            'color' => $def['color'],
            'position' => $def['position'],
        ]);
    }

    return compact('workspace', 'user', 'team', 'states');
}

/**
 * Quick helper to build an issue under the given team using the next number.
 */
function makeIssue(Team $team, Workspace $workspace, WorkflowState $state, array $overrides = []): Issue
{
    $team->refresh();
    $next = ((int) $team->issue_counter) + 1;
    $team->update(['issue_counter' => $next]);

    return Issue::create(array_merge([
        'workspace_id' => $workspace->id,
        'team_id' => $team->id,
        'number' => $next,
        'title' => 'Test issue',
        'workflow_state_id' => $state->id,
        'priority' => 0,
        'creator_user_id' => $workspace->owner_user_id,
    ], $overrides));
}

/**
 * Passport needs an RSA pair to mint tokens. Machines without
 * storage/oauth-*.key (CI) get a throwaway pair for the test process.
 */
function usePassportTestKeys(): void
{
    static $pair = null;

    if (is_file(storage_path('oauth-private.key')) && is_file(storage_path('oauth-public.key'))) {
        return;
    }

    if ($pair === null) {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $private);
        $pair = ['private' => $private, 'public' => openssl_pkey_get_details($key)['key']];
    }

    config(['passport.private_key' => $pair['private'], 'passport.public_key' => $pair['public']]);
}

/**
 * A workspace (via makeWorkspaceFixture) with two clients, each owning one
 * project, and a portal contact user for the first client.
 *
 * Issues in the client's project: an épica (`epic`) with a child task
 * (`child`), plus a loose task (`loose`). `foreign` lives in the other
 * client's project and `internal` in a project with no client.
 *
 * @return array<string, mixed>
 */
function makeClientFixture(): array
{
    $fix = makeWorkspaceFixture();
    $ws = $fix['workspace'];

    $client = Client::query()->create([
        'workspace_id' => $ws->id, 'type' => 'empresa',
        'company_name' => 'Clínica Ejemplo SL', 'email' => 'contacto@clinica.test',
    ]);
    $otherClient = Client::query()->create([
        'workspace_id' => $ws->id, 'type' => 'persona',
        'first_name' => 'Ana', 'last_name' => 'Pérez', 'email' => 'ana@otra.test',
    ]);

    $contact = User::factory()->create(['email' => 'portal@clinica.test']);
    $contact->forceFill(['client_id' => $client->id])->save();

    $mkProject = fn (string $name, ?int $clientId) => Project::query()->create([
        'workspace_id' => $ws->id, 'client_id' => $clientId, 'name' => $name,
        'slug' => Str::slug($name), 'state' => 'started',
        'creator_user_id' => $fix['user']->id,
    ]);
    $project = $mkProject('Web de reservas', $client->id);
    $otherProject = $mkProject('App de Ana', $otherClient->id);
    $internalProject = $mkProject('Interno', null);

    $s = $fix['states'];
    $epic = makeIssue($fix['team'], $ws, $s['Todo'], ['title' => 'Reservas online', 'project_id' => $project->id, 'estimate' => 8]);
    $child = makeIssue($fix['team'], $ws, $s['In Progress'], ['title' => 'Formulario de cita', 'project_id' => $project->id, 'parent_issue_id' => $epic->id]);
    $loose = makeIssue($fix['team'], $ws, $s['Backlog'], ['title' => 'Exportar PDF', 'project_id' => $project->id]);
    $foreign = makeIssue($fix['team'], $ws, $s['Todo'], ['title' => 'Cosa de Ana', 'project_id' => $otherProject->id]);
    $internal = makeIssue($fix['team'], $ws, $s['Todo'], ['title' => 'Refactor interno', 'project_id' => $internalProject->id]);

    return $fix + compact('client', 'otherClient', 'contact', 'project', 'otherProject', 'internalProject', 'epic', 'child', 'loose', 'foreign', 'internal');
}

/**
 * makeClientFixture() plus a draft offer for the client with two packages:
 * `pkgA` (the loose task) and `pkgB` (the épica's child), where B depends
 * on A.
 *
 * @return array<string, mixed>
 */
function makeOfferFixture(): array
{
    $f = makeClientFixture();

    $offer = Offer::query()->create([
        'workspace_id' => $f['workspace']->id, 'client_id' => $f['client']->id,
        'project_id' => $f['project']->id, 'number' => '2026-001', 'title' => 'Fase 1',
        'vat_rate' => 21, 'created_by_user_id' => $f['user']->id,
    ]);
    $pkgA = $offer->packages()->create(['title' => 'Exportaciones', 'price_cents' => 50000, 'lead_time_days' => 10, 'position' => 1]);
    $pkgB = $offer->packages()->create(['title' => 'Citas online', 'price_cents' => 120000, 'lead_time_days' => 20, 'position' => 2]);
    $pkgA->issues()->attach($f['loose']->id);
    $pkgB->issues()->attach($f['child']->id);
    $pkgB->dependencies()->attach($pkgA->id);

    return $f + compact('offer', 'pkgA', 'pkgB');
}

/** Marks an offer as sent the way OfferSender does (status + snapshots). */
function sendOffer(Offer $offer): void
{
    app(OfferSender::class)->send($offer);
}

/** Adds a workspace member with the given role to a fixture. */
function addMember(array $f, string $role): User
{
    $u = User::factory()->create();
    WorkspaceMember::query()->create([
        'workspace_id' => $f['workspace']->id, 'user_id' => $u->id, 'role' => $role, 'joined_at' => now(),
    ]);

    return $u;
}

/**
 * makeClientFixture() plus an enabled support widget on the client's
 * project, allowed from https://app.clinica.test.
 *
 * @return array<string, mixed>
 */
function makeWidgetFixture(): array
{
    $f = makeClientFixture();
    $f['project']->teams()->syncWithoutDetaching([$f['team']->id]);

    $widget = SupportWidget::query()->create([
        'workspace_id' => $f['workspace']->id,
        'project_id' => $f['project']->id,
        'team_id' => $f['team']->id,
        'public_key' => 'wk_'.str_repeat('a', 29),
        'secret' => 'secreto-de-firma-del-cliente',
        'allowed_origins' => ['https://app.clinica.test'],
        'enabled' => true,
    ]);

    return $f + compact('widget');
}

/** An identity token as the client's backend would sign it. */
function widgetIdentityToken(string $secret, array $payload): string
{
    $b64 = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    $body = $b64(json_encode($payload));

    return $body.'.'.$b64(hash_hmac('sha256', $body, $secret, true));
}
