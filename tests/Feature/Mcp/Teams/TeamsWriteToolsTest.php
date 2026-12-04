<?php

declare(strict_types=1);

use App\Mcp\Servers\AimsServer;
use App\Models\User;
use App\Modules\Teams\Mcp\Tools\LabelsDelete;
use App\Modules\Teams\Mcp\Tools\LabelsUpdate;
use App\Modules\Teams\Mcp\Tools\TeamsMembers;
use App\Modules\Teams\Mcp\Tools\TeamsUpdate;
use App\Modules\Teams\Models\Label;
use App\Modules\Teams\Models\Team;
use App\Modules\Teams\Models\TeamMember;

if (! function_exists('mcpToolJson')) {
    function mcpToolJson(object $response): array
    {
        $method = new ReflectionMethod($response, 'content');
        $method->setAccessible(true);

        return json_decode(implode('', $method->invoke($response)), true) ?: [];
    }
}

beforeEach(function () {
    $this->f = makeWorkspaceFixture();
    $this->team = $this->f['team'];
});

// teams-update

it('updates team settings and normalizes color and repo', function () {
    $body = mcpToolJson(AimsServer::actingAs($this->f['user'])->tool(TeamsUpdate::class, [
        'team_key' => 'eng', 'name' => 'Ingeniería', 'color' => '22c55e', 'sprint_length_weeks' => 3, 'github_repo_full_name' => 'acme/app',
    ])->assertOk()->assertHasNoErrors());

    expect($body['summary'])->toBe('Equipo ENG actualizado: nombre, color, repositorio, duración del sprint.')
        ->and($body['team'])->toMatchArray(['key' => 'ENG', 'name' => 'Ingeniería', 'color' => '#22c55e', 'sprint_length_weeks' => 3]);
});

it('refuses teams-update to a plain member, like the web', function () {
    $member = addMember($this->f, 'member');

    AimsServer::actingAs($member)->tool(TeamsUpdate::class, ['team_key' => 'ENG', 'name' => 'X'])
        ->assertHasErrors(['Solo los administradores']);

    expect($this->team->fresh()->name)->toBe('Engineering');
});

it('lists teams for an unknown key and never touches another workspace', function () {
    $mine = $this->f;
    $other = makeWorkspaceFixture(['team' => ['key' => 'OPS', 'name' => 'Ops']]);

    AimsServer::actingAs($mine['user'])->tool(TeamsUpdate::class, [
        'team_key' => 'OPS', 'name' => 'Robado', 'workspace_slug' => $mine['workspace']->slug,
    ])->assertHasErrors(['No existe el equipo «OPS»', 'ENG (Engineering)']);

    expect($other['team']->fresh()->name)->toBe('Ops');
});

// teams-members

it('adds, lists and removes team members by email', function () {
    $ana = addMember($this->f, 'member');

    AimsServer::actingAs($this->f['user'])->tool(TeamsMembers::class, [
        'action' => 'add', 'team_key' => 'ENG', 'user' => strtoupper($ana->email), 'role' => 'lead',
    ])->assertOk()->assertHasNoErrors()->assertSee("{$ana->name} entra en ENG como lead");

    AimsServer::actingAs($this->f['user'])->tool(TeamsMembers::class, [
        'action' => 'add', 'team_key' => 'ENG', 'user' => $ana->email,
    ])->assertHasErrors(['ya es miembro de ENG (rol lead)']);

    AimsServer::actingAs($this->f['user'])->tool(TeamsMembers::class, ['action' => 'list', 'team_key' => 'ENG'])
        ->assertOk()->assertSee($ana->email);

    AimsServer::actingAs($this->f['user'])->tool(TeamsMembers::class, [
        'action' => 'remove', 'team_key' => 'ENG', 'user' => $ana->email,
    ])->assertOk()->assertHasNoErrors();

    expect(TeamMember::query()->where('user_id', $ana->id)->exists())->toBeFalse();
});

it('never adds someone outside the workspace and errors on removing a non-member', function () {
    $stranger = User::factory()->create();
    $ana = addMember($this->f, 'member');

    AimsServer::actingAs($this->f['user'])->tool(TeamsMembers::class, [
        'action' => 'add', 'team_key' => 'ENG', 'user' => $stranger->email,
    ])->assertHasErrors(['no es miembro de este espacio', 'workspace-invite']);

    AimsServer::actingAs($this->f['user'])->tool(TeamsMembers::class, [
        'action' => 'remove', 'team_key' => 'ENG', 'user' => $ana->email,
    ])->assertHasErrors(['no está en ENG']);

    expect(TeamMember::query()->count())->toBe(0);
});

it('refuses team membership changes to a member, like the web', function () {
    $member = addMember($this->f, 'member');

    AimsServer::actingAs($member)->tool(TeamsMembers::class, ['action' => 'add', 'team_key' => 'ENG', 'user' => 'me'])
        ->assertHasErrors(['Solo los administradores']);

    expect(TeamMember::query()->count())->toBe(0);
});

// labels-update / labels-delete

it('renames a label and refuses a clash', function () {
    Label::create(['team_id' => $this->team->id, 'name' => 'Bug']);
    Label::create(['team_id' => $this->team->id, 'name' => 'Feature']);

    AimsServer::actingAs($this->f['user'])->tool(LabelsUpdate::class, ['label' => 'bug', 'name' => 'Error', 'color' => 'ef4444'])
        ->assertOk()->assertHasNoErrors()->assertSee('ahora «Error»');

    AimsServer::actingAs($this->f['user'])->tool(LabelsUpdate::class, ['label' => 'Error', 'name' => 'feature'])
        ->assertHasErrors(['ya tiene una etiqueta «Feature»']);

    expect(Label::query()->where('name', 'Error')->value('color'))->toBe('#ef4444');
});

it('asks which team when two teams share a label name', function () {
    $ops = Team::factory()->create(['workspace_id' => $this->f['workspace']->id, 'key' => 'OPS', 'name' => 'Ops']);
    Label::create(['team_id' => $this->team->id, 'name' => 'Bug']);
    Label::create(['team_id' => $ops->id, 'name' => 'Bug']);

    AimsServer::actingAs($this->f['user'])->tool(LabelsUpdate::class, ['label' => 'Bug', 'name' => 'X'])
        ->assertHasErrors(['Varias etiquetas', 'ENG', 'OPS']);

    AimsServer::actingAs($this->f['user'])->tool(LabelsUpdate::class, ['label' => 'Bug', 'team_key' => 'OPS', 'name' => 'Incidencia'])
        ->assertOk()->assertHasNoErrors();

    expect(Label::query()->where('team_id', $this->team->id)->value('name'))->toBe('Bug')
        ->and(Label::query()->where('team_id', $ops->id)->value('name'))->toBe('Incidencia');
});

it('previews a label delete with the issue count, then deletes on confirm', function () {
    $label = Label::create(['team_id' => $this->team->id, 'name' => 'Bug']);
    $issue = makeIssue($this->team, $this->f['workspace'], $this->f['states']['Todo']);
    $issue->labels()->attach($label->id);

    AimsServer::actingAs($this->f['user'])->tool(LabelsDelete::class, ['label' => 'bug'])
        ->assertHasErrors(['No se ha borrado nada', 'llevan 1 tarea(s)', 'confirm: true']);
    expect(Label::query()->find($label->id))->not->toBeNull();

    AimsServer::actingAs($this->f['user'])->tool(LabelsDelete::class, ['label' => 'bug', 'confirm' => true])
        ->assertOk()->assertHasNoErrors();

    expect(Label::query()->find($label->id))->toBeNull()
        ->and($issue->labels()->count())->toBe(0);
});

it('refuses label edits to a member and never reaches another workspace label', function () {
    $member = addMember($this->f, 'member');
    $mine = $this->f;
    Label::create(['team_id' => $this->team->id, 'name' => 'Bug']);

    AimsServer::actingAs($member)->tool(LabelsDelete::class, ['label' => 'Bug', 'confirm' => true])
        ->assertHasErrors(['Solo los administradores']);

    $other = makeWorkspaceFixture();
    $foreign = Label::create(['team_id' => $other['team']->id, 'name' => 'Ajena']);

    AimsServer::actingAs($mine['user'])->tool(LabelsDelete::class, [
        'label' => (string) $foreign->id, 'confirm' => true, 'workspace_slug' => $mine['workspace']->slug,
    ])->assertHasErrors(['No existe la etiqueta']);

    expect(Label::query()->count())->toBe(2);
});
