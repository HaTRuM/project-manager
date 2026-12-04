<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Clients\Models\Client;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceInvitation;
use App\Modules\Workspaces\Models\WorkspaceMember;

beforeEach(function () {
    $fix = makeWorkspaceFixture();
    $this->owner = $fix['user'];
    $this->workspace = $fix['workspace'];

    // A second workspace the owner shares with the people they can find.
    $this->shared = Workspace::factory()->create(['owner_user_id' => $this->owner->id]);
    WorkspaceMember::create(['workspace_id' => $this->shared->id, 'user_id' => $this->owner->id, 'role' => 'member', 'joined_at' => now()]);
    $this->colleague = function (array $attrs): User {
        $u = User::factory()->create($attrs);
        WorkspaceMember::create(['workspace_id' => $this->shared->id, 'user_id' => $u->id, 'role' => 'member', 'joined_at' => now()]);

        return $u;
    };
});

it('lets an owner search registered users by name or email, excluding current members', function () {
    ($this->colleague)(['name' => 'Alice Anderson', 'email' => 'alice@example.com']);
    $bob = ($this->colleague)(['name' => 'Bob Brown', 'email' => 'bob@example.com']);
    WorkspaceMember::create(['workspace_id' => $this->workspace->id, 'user_id' => $bob->id, 'role' => 'member', 'joined_at' => now()]);

    $res = $this->actingAs($this->owner)
        ->withSession(['current_workspace_id' => $this->workspace->id])
        ->getJson('/workspace/users/search?q=al');

    $res->assertOk();
    $emails = collect($res->json('data'))->pluck('email')->all();
    expect($emails)->toContain('alice@example.com')->and($emails)->not->toContain('bob@example.com');
});

it('flags users with a pending invitation', function () {
    ($this->colleague)(['name' => 'Carol', 'email' => 'carol@example.com']);
    WorkspaceInvitation::create([
        'workspace_id' => $this->workspace->id,
        'email' => 'carol@example.com',
        'role' => 'member',
        'token' => str_repeat('c', 64),
        'invited_by_user_id' => $this->owner->id,
        'expires_at' => now()->addDay(),
    ]);

    $res = $this->actingAs($this->owner)
        ->withSession(['current_workspace_id' => $this->workspace->id])
        ->getJson('/workspace/users/search?q=carol');

    expect(collect($res->json('data'))->firstWhere('email', 'carol@example.com')['invited'])->toBeTrue();
});

it('never lists strangers, client contacts or disabled users', function () {
    User::factory()->create(['name' => 'Alan Stranger', 'email' => 'alan@elsewhere.test']);
    $client = Client::query()->create([
        'workspace_id' => $this->shared->id, 'type' => 'persona',
        'first_name' => 'Alba', 'last_name' => 'Cliente', 'email' => 'alba@cliente.test',
    ]);
    ($this->colleague)(['name' => 'Alba Cliente', 'email' => 'alba@cliente.test'])
        ->forceFill(['client_id' => $client->id])->save();
    ($this->colleague)(['name' => 'Alma Baja', 'email' => 'alma@example.com'])
        ->forceFill(['disabled_at' => now()])->save();
    ($this->colleague)(['name' => 'Alicia Activa', 'email' => 'alicia@example.com']);

    $res = $this->actingAs($this->owner)
        ->withSession(['current_workspace_id' => $this->workspace->id])
        ->getJson('/workspace/users/search?q=al');

    expect(collect($res->json('data'))->pluck('email')->all())->toBe(['alicia@example.com']);
});

it('returns empty for a short query', function () {
    $res = $this->actingAs($this->owner)
        ->withSession(['current_workspace_id' => $this->workspace->id])
        ->getJson('/workspace/users/search?q=a');
    expect($res->json('data'))->toBe([]);
});

it('forbids a non-admin from searching users', function () {
    $member = User::factory()->create();
    WorkspaceMember::create(['workspace_id' => $this->workspace->id, 'user_id' => $member->id, 'role' => 'member', 'joined_at' => now()]);

    $this->actingAs($member)
        ->withSession(['current_workspace_id' => $this->workspace->id])
        ->getJson('/workspace/users/search?q=alice')
        ->assertForbidden();
});
