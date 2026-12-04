<?php

declare(strict_types=1);

use App\Mcp\Servers\AimsServer;
use App\Models\User;
use App\Modules\Workspaces\Mcp\Tools\WorkspaceInvite;
use App\Modules\Workspaces\Mcp\Tools\WorkspaceRequests;
use App\Modules\Workspaces\Mcp\Tools\WorkspaceUpdate;
use App\Modules\Workspaces\Models\WorkspaceInvitation;
use App\Modules\Workspaces\Models\WorkspaceJoinRequest;
use App\Modules\Workspaces\Models\WorkspaceMember;
use App\Modules\Workspaces\Notifications\WorkspaceInvitationNotification;
use App\Modules\Workspaces\Notifications\WorkspaceJoinDecisionNotification;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    $this->f = makeWorkspaceFixture();
    $this->ws = $this->f['workspace'];
});

// workspace-invite

it('previews an invitation without sending, then sends it on confirm', function () {
    AimsServer::actingAs($this->f['user'])->tool(WorkspaceInvite::class, ['email' => 'Lucia@Clinica.test', 'role' => 'guest'])
        ->assertHasErrors(['No se ha enviado nada', 'lucia@clinica.test', 'como guest', 'confirm: true']);

    Notification::assertNothingSent();
    expect(WorkspaceInvitation::query()->count())->toBe(0);

    AimsServer::actingAs($this->f['user'])->tool(WorkspaceInvite::class, ['email' => 'lucia@clinica.test', 'role' => 'guest', 'confirm' => true])
        ->assertOk()->assertHasNoErrors()->assertSee('Invitación enviada a lucia@clinica.test');

    $invitation = WorkspaceInvitation::query()->firstOrFail();
    expect($invitation->role)->toBe('guest')->and($invitation->workspace_id)->toBe($this->ws->id);
    Notification::assertSentOnDemand(
        WorkspaceInvitationNotification::class,
        fn ($n, array $channels, AnonymousNotifiable $notifiable): bool => $notifiable->routes['mail'] === 'lucia@clinica.test',
    );
});

it('does not invite someone already in the workspace', function () {
    $ana = addMember($this->f, 'member');

    AimsServer::actingAs($this->f['user'])->tool(WorkspaceInvite::class, ['email' => $ana->email, 'confirm' => true])
        ->assertHasErrors(['ya es miembro']);

    Notification::assertNothingSent();
});

it('refuses invitations from a plain member, like the web', function () {
    $member = addMember($this->f, 'member');

    AimsServer::actingAs($member)->tool(WorkspaceInvite::class, ['email' => 'x@y.test', 'confirm' => true])
        ->assertHasErrors(['Solo los administradores']);

    Notification::assertNothingSent();
});

it('never invites into a workspace the caller does not belong to', function () {
    $mine = $this->f;
    $other = makeWorkspaceFixture();

    AimsServer::actingAs($mine['user'])->tool(WorkspaceInvite::class, [
        'email' => 'x@y.test', 'confirm' => true, 'workspace_slug' => $other['workspace']->slug,
    ])->assertHasErrors(['not a member']);

    Notification::assertNothingSent();
});

// workspace-requests

it('lists, previews and approves a join request by email', function () {
    $pedro = User::factory()->create(['email' => 'pedro@x.test']);
    WorkspaceJoinRequest::create(['workspace_id' => $this->ws->id, 'user_id' => $pedro->id, 'status' => 'pending', 'message' => 'Hola']);

    AimsServer::actingAs($this->f['user'])->tool(WorkspaceRequests::class, ['action' => 'list'])
        ->assertOk()->assertSee('pedro@x.test');

    AimsServer::actingAs($this->f['user'])->tool(WorkspaceRequests::class, ['action' => 'approve', 'email' => 'PEDRO@x.test'])
        ->assertHasErrors(['No se ha cambiado ni enviado nada', 'Se aceptaría a', 'confirm: true']);
    Notification::assertNothingSent();

    AimsServer::actingAs($this->f['user'])->tool(WorkspaceRequests::class, ['action' => 'approve', 'email' => 'pedro@x.test', 'confirm' => true])
        ->assertOk()->assertHasNoErrors();

    expect(WorkspaceMember::query()->where('workspace_id', $this->ws->id)->where('user_id', $pedro->id)->value('role'))->toBe('member');
    Notification::assertSentTo($pedro, WorkspaceJoinDecisionNotification::class);
});

it('rejects a request and never touches another workspace\'s requests', function () {
    $mine = $this->f;
    $pedro = User::factory()->create(['email' => 'pedro@x.test']);
    WorkspaceJoinRequest::create(['workspace_id' => $this->ws->id, 'user_id' => $pedro->id, 'status' => 'pending']);
    $other = makeWorkspaceFixture();
    $foreign = WorkspaceJoinRequest::create(['workspace_id' => $other['workspace']->id, 'user_id' => User::factory()->create(['email' => 'eva@x.test'])->id, 'status' => 'pending']);

    AimsServer::actingAs($mine['user'])->tool(WorkspaceRequests::class, [
        'action' => 'approve', 'email' => 'eva@x.test', 'confirm' => true, 'workspace_slug' => $mine['workspace']->slug,
    ])->assertHasErrors(['No hay ninguna solicitud pendiente de «eva@x.test»', 'pedro@x.test']);
    expect($foreign->fresh()->status)->toBe('pending');

    AimsServer::actingAs($mine['user'])->tool(WorkspaceRequests::class, [
        'action' => 'reject', 'email' => 'pedro@x.test', 'confirm' => true, 'workspace_slug' => $mine['workspace']->slug,
    ])->assertOk()->assertHasNoErrors();

    expect(WorkspaceJoinRequest::query()->where('user_id', $pedro->id)->value('status'))->toBe('rejected')
        ->and(WorkspaceMember::query()->where('user_id', $pedro->id)->exists())->toBeFalse();
});

it('refuses join decisions to a plain member, like the web', function () {
    $member = addMember($this->f, 'member');

    AimsServer::actingAs($member)->tool(WorkspaceRequests::class, ['action' => 'list'])
        ->assertHasErrors(['Solo los administradores']);
});

// workspace-update

it('renames the workspace and sets its color', function () {
    AimsServer::actingAs($this->f['user'])->tool(WorkspaceUpdate::class, ['name' => 'Clínica Norte', 'color' => '6366f1'])
        ->assertOk()->assertHasNoErrors()->assertSee('ahora «Clínica Norte»');

    $ws = $this->ws->fresh();
    expect($ws->name)->toBe('Clínica Norte')->and($ws->settings['color'])->toBe('#6366f1');
});

it('refuses workspace-update to a plain member and writes nothing', function () {
    $member = addMember($this->f, 'member');

    AimsServer::actingAs($member)->tool(WorkspaceUpdate::class, ['name' => 'Mío'])
        ->assertHasErrors(['Solo los administradores']);

    expect($this->ws->fresh()->name)->not->toBe('Mío');
});
