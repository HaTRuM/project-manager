<?php

declare(strict_types=1);

use App\Mcp\Servers\AimsServer;
use App\Models\User;
use App\Modules\Initiatives\Mcp\Tools\InitiativesProjects;
use App\Modules\Initiatives\Mcp\Tools\InitiativesUpdate;
use App\Modules\Initiatives\Models\Initiative;
use App\Modules\Projects\Models\Project;

beforeEach(function () {
    $other = makeWorkspaceFixture(['team' => ['key' => 'OPS']]);
    $this->foreign = Initiative::query()->create([
        'workspace_id' => $other['workspace']->id, 'name' => 'Iniciativa ajena', 'slug' => 'iniciativa-ajena', 'state' => 'planned',
    ]);
    $this->foreignProject = Project::query()->create([
        'workspace_id' => $other['workspace']->id, 'name' => 'Proyecto ajeno', 'slug' => 'proyecto-ajeno',
        'state' => 'started', 'creator_user_id' => $other['user']->id,
    ]);

    $this->f = makeClientFixture();
    $this->user = $this->f['user'];
    $ws = $this->f['workspace'];
    $this->initiative = Initiative::query()->create(['workspace_id' => $ws->id, 'name' => 'Crecer en clínicas', 'slug' => 'crecer-en-clinicas', 'state' => 'planned']);
    $this->call = fn (string $tool, array $args, $user = null) => AimsServer::actingAs($user ?? $this->user)->tool($tool, $args);
});

/* ---------- initiatives-update ---------- */

it('updates an initiative by name and stamps completion', function () {
    ($this->call)(InitiativesUpdate::class, [
        'initiative' => 'crecer en clinicas', 'name' => 'Crecer en clínicas 2027',
        'state' => 'completed', 'owner' => 'me', 'target_date' => '2027-06-30',
    ])->assertOk()->assertSee('Crecer en clínicas 2027');

    $i = $this->initiative->fresh();
    expect($i->name)->toBe('Crecer en clínicas 2027')
        ->and($i->completed_at)->not->toBeNull()
        ->and($i->owner_user_id)->toBe($this->user->id)
        ->and($i->target_date->toDateString())->toBe('2027-06-30');

    ($this->call)(InitiativesUpdate::class, ['initiative' => 'crecer-en-clinicas', 'state' => 'active', 'owner' => '', 'target_date' => ''])
        ->assertOk();
    $i->refresh();
    expect($i->completed_at)->toBeNull()->and($i->owner_user_id)->toBeNull()->and($i->target_date)->toBeNull();
});

it('nests an initiative and refuses cycles', function () {
    $child = Initiative::query()->create(['workspace_id' => $this->f['workspace']->id, 'name' => 'Abrir Vigo', 'slug' => 'abrir-vigo', 'state' => 'planned']);

    ($this->call)(InitiativesUpdate::class, ['initiative' => 'abrir-vigo', 'parent' => 'Crecer en clínicas'])->assertOk();
    expect($child->fresh()->parent_initiative_id)->toBe($this->initiative->id);

    ($this->call)(InitiativesUpdate::class, ['initiative' => 'crecer-en-clinicas', 'parent' => 'abrir-vigo'])
        ->assertHasErrors(['no puede ser la iniciativa padre']);
    expect($this->initiative->fresh()->parent_initiative_id)->toBeNull();
});

it('refuses an owner outside the workspace and writes nothing', function () {
    $outsider = User::factory()->create();

    ($this->call)(InitiativesUpdate::class, ['initiative' => 'crecer-en-clinicas', 'name' => 'Otro', 'owner' => $outsider->email])
        ->assertHasErrors(['no es miembro']);

    expect($this->initiative->fresh()->name)->toBe('Crecer en clínicas');
});

it('lists initiatives instead of guessing', function () {
    Initiative::query()->create(['workspace_id' => $this->f['workspace']->id, 'name' => 'Crecer en hospitales', 'slug' => 'crecer-en-hospitales', 'state' => 'planned']);

    ($this->call)(InitiativesUpdate::class, ['initiative' => 'crecer', 'name' => 'X'])
        ->assertHasErrors(['Varias iniciativas', 'crecer-en-clinicas', 'crecer-en-hospitales']);

    expect(Initiative::query()->withoutGlobalScopes()->where('name', 'X')->exists())->toBeFalse();
});

it('cannot update an initiative of another workspace', function () {
    ($this->call)(InitiativesUpdate::class, ['initiative' => 'iniciativa-ajena', 'name' => 'Hackeada'])
        ->assertHasErrors(['Ninguna iniciativa']);

    expect($this->foreign->fresh()->name)->toBe('Iniciativa ajena');
});

/* ---------- initiatives-projects ---------- */

it('links and unlinks projects by name', function () {
    ($this->call)(InitiativesProjects::class, ['initiative' => 'crecer-en-clinicas', 'action' => 'add', 'projects' => ['Web de reservas', 'interno']])
        ->assertOk()->assertSee('web-de-reservas');
    expect($this->initiative->projects()->pluck('projects.slug')->sort()->values()->all())->toBe(['interno', 'web-de-reservas']);

    ($this->call)(InitiativesProjects::class, ['initiative' => 'crecer-en-clinicas', 'action' => 'add', 'projects' => ['interno']])
        ->assertOk()->assertSee('Ya estaban vinculados');

    ($this->call)(InitiativesProjects::class, ['initiative' => 'crecer-en-clinicas', 'action' => 'remove', 'projects' => ['interno']])
        ->assertOk();
    expect($this->initiative->projects()->pluck('projects.slug')->all())->toBe(['web-de-reservas']);
});

it('links nothing when one project is unknown or from another workspace', function () {
    ($this->call)(InitiativesProjects::class, ['initiative' => 'crecer-en-clinicas', 'action' => 'add', 'projects' => ['web-de-reservas', 'proyecto-ajeno']])
        ->assertHasErrors(['Ningún proyecto', 'No se ha cambiado nada']);

    expect($this->initiative->projects()->count())->toBe(0);
});

it('cannot link projects to an initiative of another workspace', function () {
    ($this->call)(InitiativesProjects::class, ['initiative' => 'iniciativa-ajena', 'action' => 'add', 'projects' => ['web-de-reservas']])
        ->assertHasErrors(['Ninguna iniciativa']);

    expect($this->foreign->projects()->withoutGlobalScopes()->count())->toBe(0);
});
