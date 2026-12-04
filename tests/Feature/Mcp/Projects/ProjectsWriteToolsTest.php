<?php

declare(strict_types=1);

use App\Mcp\Servers\AimsServer;
use App\Models\User;
use App\Modules\Issues\Models\Issue;
use App\Modules\Projects\Mcp\Tools\BacklogReorder;
use App\Modules\Projects\Mcp\Tools\MilestonesUpdate;
use App\Modules\Projects\Mcp\Tools\ProjectsDelete;
use App\Modules\Projects\Mcp\Tools\ProjectsLabels;
use App\Modules\Projects\Mcp\Tools\ProjectsMembers;
use App\Modules\Projects\Mcp\Tools\ProjectsResources;
use App\Modules\Projects\Mcp\Tools\ProjectsRestore;
use App\Modules\Projects\Mcp\Tools\ProjectsTrash;
use App\Modules\Projects\Models\Project;
use App\Modules\Projects\Models\ProjectMember;
use App\Modules\Projects\Models\ProjectMilestone;
use App\Modules\Projects\Models\ProjectResource;
use App\Modules\Teams\Models\Label;
use App\Modules\Teams\Models\Team;

beforeEach(function () {
    // Another workspace first: makeWorkspaceFixture() rebinds the current one.
    $other = makeWorkspaceFixture(['team' => ['key' => 'OPS']]);
    $this->foreign = Project::query()->create([
        'workspace_id' => $other['workspace']->id, 'name' => 'Proyecto ajeno', 'slug' => 'proyecto-ajeno',
        'state' => 'started', 'creator_user_id' => $other['user']->id,
    ]);
    $this->foreignMilestone = ProjectMilestone::query()->create(['project_id' => $this->foreign->id, 'name' => 'Fase 1', 'sort_order' => 1]);

    $this->f = makeClientFixture();
    $this->user = $this->f['user'];
    $this->project = $this->f['project']; // «Web de reservas», ENG-1 (épica), ENG-2 (hija), ENG-3
    $this->trashedAt = fn (Project $p) => Project::withoutGlobalScopes()->withTrashed()->find($p->id)?->deleted_at;
    $this->call = fn (string $tool, array $args, $user = null) => AimsServer::actingAs($user ?? $this->user)->tool($tool, $args);
});

/* ---------- projects-trash / projects-restore / projects-delete ---------- */

it('previews a trash without confirm and moves nothing', function () {
    ($this->call)(ProjectsTrash::class, ['project' => 'Web de reservas'])
        ->assertHasErrors(['No se ha movido nada', '3 tareas', 'project: "web-de-reservas"', 'confirm: true']);

    expect(($this->trashedAt)($this->project))->toBeNull();
});

it('never trashes a project found by loose words, even confirmed', function () {
    ($this->call)(ProjectsTrash::class, ['project' => 'reservas', 'confirm' => true])
        ->assertHasErrors(['project: "web-de-reservas"']);

    expect(($this->trashedAt)($this->project))->toBeNull();
});

it('trashes and restores a project with its issues and milestones', function () {
    $milestone = ProjectMilestone::query()->create(['project_id' => $this->project->id, 'name' => 'MVP', 'sort_order' => 1]);

    ($this->call)(ProjectsTrash::class, ['project' => 'web-de-reservas', 'confirm' => true])
        ->assertOk()->assertSee('papelera');

    expect(($this->trashedAt)($this->project))->not->toBeNull()
        ->and(Issue::query()->find($this->f['loose']->id))->toBeNull()
        ->and(ProjectMilestone::query()->find($milestone->id))->toBeNull();

    ($this->call)(ProjectsRestore::class, ['project' => 'Web de reservas'])
        ->assertOk()->assertSee('restaurado');

    expect(($this->trashedAt)($this->project))->toBeNull()
        ->and(Issue::query()->find($this->f['loose']->id))->not->toBeNull()
        ->and(ProjectMilestone::query()->find($milestone->id))->not->toBeNull();
});

it('refuses trash and restore to guests', function () {
    $guest = addMember($this->f, 'guest');

    ($this->call)(ProjectsTrash::class, ['project' => 'web-de-reservas', 'confirm' => true], $guest)
        ->assertHasErrors(['invitados']);
    expect(($this->trashedAt)($this->project))->toBeNull();

    $this->project->delete();
    ($this->call)(ProjectsRestore::class, ['project' => 'web-de-reservas'], $guest)
        ->assertHasErrors(['invitados']);
    expect(($this->trashedAt)($this->project))->not->toBeNull();
});

it('cannot trash a project of another workspace', function () {
    ($this->call)(ProjectsTrash::class, ['project' => 'proyecto-ajeno', 'confirm' => true])
        ->assertHasErrors(['Ningún proyecto']);

    expect(($this->trashedAt)($this->foreign))->toBeNull();
});

it('lists candidates instead of guessing when several projects match', function () {
    Project::query()->create([
        'workspace_id' => $this->f['workspace']->id, 'name' => 'Web corporativa', 'slug' => 'web-corporativa',
        'state' => 'started', 'creator_user_id' => $this->user->id,
    ]);

    ($this->call)(ProjectsTrash::class, ['project' => 'web', 'confirm' => true])
        ->assertHasErrors(['Varios proyectos', 'web-corporativa', 'web-de-reservas']);

    expect(($this->trashedAt)($this->project))->toBeNull();
});

it('deletes a trashed project forever only with confirm, as an admin', function () {
    $this->project->delete();

    ($this->call)(ProjectsDelete::class, ['project' => 'web-de-reservas'])
        ->assertHasErrors(['No se ha borrado nada', 'PARA SIEMPRE', 'confirm: true']);
    expect(Project::withoutGlobalScopes()->withTrashed()->find($this->project->id))->not->toBeNull();

    ($this->call)(ProjectsDelete::class, ['project' => 'web-de-reservas', 'confirm' => true])
        ->assertOk()->assertSee('para siempre');
    expect(Project::withoutGlobalScopes()->withTrashed()->find($this->project->id))->toBeNull();
});

it('refuses delete forever to non-admins', function () {
    $this->project->delete();
    $member = addMember($this->f, 'member');

    ($this->call)(ProjectsDelete::class, ['project' => 'web-de-reservas', 'confirm' => true], $member)
        ->assertHasErrors(['administradores']);

    expect(Project::withoutGlobalScopes()->withTrashed()->find($this->project->id))->not->toBeNull();
});

it('refuses to delete forever a project that is not in the trash', function () {
    ($this->call)(ProjectsDelete::class, ['project' => 'web-de-reservas', 'confirm' => true])
        ->assertHasErrors(['no está en la papelera', 'projects-trash']);

    expect(($this->trashedAt)($this->project))->toBeNull();
});

it('cannot delete forever a trashed project of another workspace', function () {
    $this->foreign->delete();

    ($this->call)(ProjectsDelete::class, ['project' => 'proyecto-ajeno', 'confirm' => true])
        ->assertHasErrors(['Ningún proyecto']);

    expect(Project::withoutGlobalScopes()->withTrashed()->find($this->foreign->id))->not->toBeNull();
});

/* ---------- milestones-update ---------- */

it('updates and completes a milestone by name', function () {
    $m = ProjectMilestone::query()->create(['project_id' => $this->project->id, 'name' => 'MVP', 'sort_order' => 1]);

    ($this->call)(MilestonesUpdate::class, [
        'project' => 'Web de reservas', 'milestone' => 'mvp', 'name' => 'MVP público',
        'target_date' => '2027-01-15', 'completed' => true,
    ])->assertOk()->assertSee('completado');

    $m->refresh();
    expect($m->name)->toBe('MVP público')
        ->and($m->target_date->toDateString())->toBe('2027-01-15')
        ->and($m->completed_at)->not->toBeNull();

    ($this->call)(MilestonesUpdate::class, ['project' => 'web-de-reservas', 'milestone' => 'MVP público', 'completed' => false, 'target_date' => ''])
        ->assertOk();
    $m->refresh();
    expect($m->completed_at)->toBeNull()->and($m->target_date)->toBeNull();
});

it('lists milestones instead of guessing', function () {
    ProjectMilestone::query()->create(['project_id' => $this->project->id, 'name' => 'Fase 1 diseño', 'sort_order' => 1]);
    ProjectMilestone::query()->create(['project_id' => $this->project->id, 'name' => 'Fase 1 desarrollo', 'sort_order' => 2]);

    ($this->call)(MilestonesUpdate::class, ['project' => 'web-de-reservas', 'milestone' => 'fase 1', 'name' => 'X'])
        ->assertHasErrors(['Varios hitos', 'Fase 1 diseño', 'Fase 1 desarrollo']);

    expect(ProjectMilestone::query()->where('name', 'X')->exists())->toBeFalse();
});

it('cannot update a milestone of another workspace', function () {
    ($this->call)(MilestonesUpdate::class, ['project' => 'proyecto-ajeno', 'milestone' => (string) $this->foreignMilestone->id, 'name' => 'Hackeado'])
        ->assertHasErrors(['Ningún proyecto']);
    ($this->call)(MilestonesUpdate::class, ['project' => 'web-de-reservas', 'milestone' => (string) $this->foreignMilestone->id, 'name' => 'Hackeado'])
        ->assertHasErrors(['Ningún hito']);

    expect($this->foreignMilestone->fresh()->name)->toBe('Fase 1');
});

/* ---------- projects-resources ---------- */

it('adds a link and removes it only with confirm', function () {
    ($this->call)(ProjectsResources::class, ['project' => 'web-de-reservas', 'action' => 'add', 'name' => 'Figma', 'url' => 'https://figma.com/x'])
        ->assertOk()->assertSee('Figma');
    $r = ProjectResource::query()->where('project_id', $this->project->id)->sole();
    expect($r->type)->toBe('link');

    ($this->call)(ProjectsResources::class, ['project' => 'web-de-reservas', 'action' => 'remove', 'resource' => 'figma'])
        ->assertHasErrors(['No se ha quitado nada', 'confirm: true']);
    expect(ProjectResource::query()->find($r->id))->not->toBeNull();

    ($this->call)(ProjectsResources::class, ['project' => 'web-de-reservas', 'action' => 'remove', 'resource' => (string) $r->id, 'confirm' => true])
        ->assertOk();
    expect(ProjectResource::query()->find($r->id))->toBeNull();
});

it('never removes a resource found by loose words, even confirmed', function () {
    $r = ProjectResource::query()->create(['project_id' => $this->project->id, 'type' => 'link', 'name' => 'Diseño en Figma', 'url' => 'https://figma.com/x']);

    ($this->call)(ProjectsResources::class, ['project' => 'web-de-reservas', 'action' => 'remove', 'resource' => 'figma', 'confirm' => true])
        ->assertHasErrors(['No se ha quitado nada', "resource: \"{$r->id}\""]);

    expect(ProjectResource::query()->find($r->id))->not->toBeNull();
});

it('refuses non-http links', function () {
    ($this->call)(ProjectsResources::class, ['project' => 'web-de-reservas', 'action' => 'add', 'name' => 'X', 'url' => 'javascript:alert(1)'])
        ->assertHasErrors(['http']);

    expect(ProjectResource::query()->count())->toBe(0);
});

it('cannot touch resources of another workspace', function () {
    $r = ProjectResource::query()->create(['project_id' => $this->foreign->id, 'type' => 'link', 'name' => 'Doc', 'url' => 'https://a.test']);

    ($this->call)(ProjectsResources::class, ['project' => 'web-de-reservas', 'action' => 'remove', 'resource' => (string) $r->id, 'confirm' => true])
        ->assertHasErrors(['Ningún recurso']);
    ($this->call)(ProjectsResources::class, ['project' => 'proyecto-ajeno', 'action' => 'add', 'name' => 'X', 'url' => 'https://x.test'])
        ->assertHasErrors(['Ningún proyecto']);

    expect(ProjectResource::query()->find($r->id))->not->toBeNull()
        ->and(ProjectResource::query()->count())->toBe(1);
});

/* ---------- projects-members ---------- */

it('adds and removes a project member by email', function () {
    $ana = addMember($this->f, 'member');

    ($this->call)(ProjectsMembers::class, ['project' => 'web-de-reservas', 'action' => 'add', 'user' => $ana->email])
        ->assertOk()->assertSee($ana->email);
    expect(ProjectMember::query()->where('project_id', $this->project->id)->where('user_id', $ana->id)->value('role'))->toBe('contributor');

    ($this->call)(ProjectsMembers::class, ['project' => 'web-de-reservas', 'action' => 'remove', 'user' => $ana->email])
        ->assertOk()->assertSee('sale de');
    expect(ProjectMember::query()->where('project_id', $this->project->id)->exists())->toBeFalse();
});

it('refuses people outside the workspace as project members', function () {
    $outsider = User::factory()->create();

    ($this->call)(ProjectsMembers::class, ['project' => 'web-de-reservas', 'action' => 'add', 'user' => $outsider->email])
        ->assertHasErrors(['no es miembro']);
    ($this->call)(ProjectsMembers::class, ['project' => 'proyecto-ajeno', 'action' => 'add', 'user' => 'me'])
        ->assertHasErrors(['Ningún proyecto']);

    expect(ProjectMember::query()->count())->toBe(0);
});

/* ---------- projects-labels ---------- */

it('adds and removes a label of a project team', function () {
    $this->project->teams()->attach($this->f['team']->id);
    Label::query()->create(['team_id' => $this->f['team']->id, 'name' => 'Urgente', 'color' => '#f00']);

    ($this->call)(ProjectsLabels::class, ['project' => 'web-de-reservas', 'action' => 'add', 'label' => 'urgente'])
        ->assertOk()->assertSee('Urgente');
    expect($this->project->labels()->count())->toBe(1);

    ($this->call)(ProjectsLabels::class, ['project' => 'web-de-reservas', 'action' => 'remove', 'label' => 'Urgente'])
        ->assertOk()->assertSee('quitada');
    expect($this->project->labels()->count())->toBe(0);
});

it('refuses labels outside the project teams and asks for the team on ambiguity', function () {
    $this->project->teams()->attach($this->f['team']->id);
    $design = Team::factory()->create(['workspace_id' => $this->f['workspace']->id, 'key' => 'DIS', 'name' => 'Diseño']);
    Label::query()->create(['team_id' => $design->id, 'name' => 'Solo diseño', 'color' => '#0f0']);

    ($this->call)(ProjectsLabels::class, ['project' => 'web-de-reservas', 'action' => 'add', 'label' => 'Solo diseño'])
        ->assertHasErrors(['No hay ninguna etiqueta']);

    $this->project->teams()->attach($design->id);
    Label::query()->create(['team_id' => $this->f['team']->id, 'name' => 'Bug', 'color' => '#f00']);
    Label::query()->create(['team_id' => $design->id, 'name' => 'Bug', 'color' => '#f00']);
    ($this->call)(ProjectsLabels::class, ['project' => 'web-de-reservas', 'action' => 'add', 'label' => 'bug'])
        ->assertHasErrors(['Varias etiquetas', 'ENG', 'DIS']);
    expect($this->project->labels()->count())->toBe(0);

    ($this->call)(ProjectsLabels::class, ['project' => 'web-de-reservas', 'action' => 'add', 'label' => 'bug', 'team_key' => 'dis'])
        ->assertOk();
    expect($this->project->labels()->sole()->team_id)->toBe($design->id);
});

it('cannot label a project of another workspace', function () {
    ($this->call)(ProjectsLabels::class, ['project' => 'proyecto-ajeno', 'action' => 'add', 'label' => 'Bug'])
        ->assertHasErrors(['Ningún proyecto']);
});

/* ---------- backlog-reorder ---------- */

it('puts an issue first and keeps the rest in order', function () {
    ($this->call)(BacklogReorder::class, ['project' => 'Web de reservas', 'order' => ['eng 3']])
        ->assertOk()->assertSee('ENG-3');

    $order = Issue::query()->where('project_id', $this->project->id)->orderBy('sort_order')->pluck('number')->all();
    expect($order)->toBe([3, 1, 2]);

    ($this->call)(BacklogReorder::class, ['project' => 'web-de-reservas', 'order' => ['ENG-3'], 'at' => 'bottom'])
        ->assertOk();
    $order = Issue::query()->where('project_id', $this->project->id)->orderBy('sort_order')->pluck('number')->all();
    expect($order)->toBe([1, 2, 3]);
});

it('changes nothing when an identifier is not in the backlog', function () {
    $before = Issue::query()->where('project_id', $this->project->id)->pluck('sort_order', 'id')->all();
    $foreignIssue = $this->f['foreign']->identifier();

    ($this->call)(BacklogReorder::class, ['project' => 'web-de-reservas', 'order' => ['ENG-3', $foreignIssue]])
        ->assertHasErrors(["«{$foreignIssue}» no es una tarea abierta", 'No se ha cambiado nada']);
    ($this->call)(BacklogReorder::class, ['project' => 'web-de-reservas', 'order' => ['ENG-3', 'ENG-3']])
        ->assertHasErrors(['dos veces']);

    expect(Issue::query()->where('project_id', $this->project->id)->pluck('sort_order', 'id')->all())->toBe($before);
});

it('cannot reorder the backlog of another workspace', function () {
    ($this->call)(BacklogReorder::class, ['project' => 'proyecto-ajeno', 'order' => ['OPS-1']])
        ->assertHasErrors(['Ningún proyecto']);
});
