<?php

declare(strict_types=1);

use App\Mcp\Servers\AimsServer;
use App\Modules\Clients\Mcp\Tools\OffersGet;
use App\Modules\Clients\Mcp\Tools\OffersPackagesUpdate;
use App\Modules\Clients\Support\DevelopmentPlan;
use App\Modules\Issues\Mcp\Tools\IssuesUpdate;
use App\Modules\Issues\Mcp\Tools\StoriesSave;
use App\Modules\Issues\Models\Issue;
use App\Modules\Review\Support\Ideas;

/*
 * The fixture has «Reservas online» with the task «Formulario de cita» (in
 * pkgB), and the loose task «Exportar PDF» (in pkgA). Here the client's
 * project gets a third level:
 *
 *   Área clínica
 *     Pedir cita      → cita1 (Done), cita2 (Todo), cita3 (Canceled)
 *     Recordatorios   → labelled Historia, no tasks yet
 *     suelta          → a task straight under the área
 */
beforeEach(function () {
    $this->f = makeOfferFixture();
    $this->mk = fn (string $title, string $state = 'Todo', ?Issue $parent = null, array $more = []) => makeIssue(
        $this->f['team'], $this->f['workspace'], $this->f['states'][$state],
        ['title' => $title, 'project_id' => $this->f['project']->id, 'parent_issue_id' => $parent?->id, 'description' => 'SECRETO interno', ...$more],
    );
    $this->area = ($this->mk)('Área clínica', 'Todo', null, ['client_summary' => 'Todo lo de la consulta.']);
    $this->story = ($this->mk)('Pedir cita', 'Todo', $this->area, ['client_summary' => 'Tus pacientes piden cita solos.']);
    $this->t1 = ($this->mk)('cita1', 'Done', $this->story);
    $this->t2 = ($this->mk)('cita2', 'Todo', $this->story);
    $this->t3 = ($this->mk)('cita3', 'Canceled', $this->story);
    $this->empty = ($this->mk)('Recordatorios', 'Backlog', $this->area);
    $this->empty->labels()->attach(Ideas::storyLabel($this->f['team'])->id);
    $this->direct = ($this->mk)('suelta', 'Todo', $this->area);
    $this->variant = ($this->mk)('Prueba B', 'Done', $this->t2, ['variant_label' => 'B']);

    $this->staff = function () {
        $this->flushSession();
        app()->instance('current.workspace', $this->f['workspace']);

        return $this->actingAs($this->f['user']);
    };
    $this->client = function () {
        $this->flushSession();
        app()->forgetInstance('current.workspace');

        return $this->actingAs($this->f['contact']);
    };
    $this->issuesUrl = fn ($pkg) => "/offers/{$this->f['offer']->id}/packages/{$pkg->id}/issues";
});

describe('the portal', function () {
    it('shows épicas, historias and tasks once each, with progress at every level', function () {
        ($this->client)()->get('/portal/proyectos/web-de-reservas')->assertOk()->assertDontSee('SECRETO')->assertDontSee('Prueba B')
            ->assertInertia(fn ($p) => $p
                // Leaves: cita1 ✓, cita2, Recordatorios, suelta, Formulario, Exportar (cita3 is cancelled).
                ->where('project.progress', ['total' => 6, 'completed' => 1, 'percent' => 16])
                ->has('areas', 1)
                ->where('areas.0.title', 'Área clínica')
                ->where('areas.0.progress', ['total' => 4, 'completed' => 1, 'percent' => 25])
                ->has('areas.0.stories', 2)
                ->where('areas.0.stories.0.title', 'Pedir cita')
                ->where('areas.0.stories.0.summary', 'Tus pacientes piden cita solos.')
                ->where('areas.0.stories.0.progress', ['total' => 2, 'completed' => 1, 'percent' => 50])
                ->where('areas.0.stories.0.status', 'En curso')
                ->has('areas.0.stories.0.tasks', 3)
                ->where('areas.0.stories.0.tasks.0', fn ($t) => collect($t)->keys()->all() === ['identifier', 'title', 'state'])
                ->where('areas.0.stories.1.title', 'Recordatorios')
                ->where('areas.0.stories.1.status', 'Sin empezar')
                ->has('areas.0.tasks', 1)->where('areas.0.tasks.0.title', 'suelta')
                ->has('stories', 1)->where('stories.0.title', 'Reservas online')
                ->has('tasks', 1)->where('tasks.0.title', 'Exportar PDF'));

        $this->get('/portal')->assertInertia(fn ($p) => $p->where('projects.0.progress.percent', 16));
        $this->get("/portal/tareas/{$this->area->identifier()}")->assertDontSee('SECRETO')->assertInertia(fn ($p) => $p
            ->where('group.progress.percent', 25)->has('group.children', 3)->where('group.children.0.progress.percent', 50));
        $this->get("/portal/tareas/{$this->t2->identifier()}")->assertInertia(fn ($p) => $p->where('group', null));
    });

    it('leaves out of the progress ideas nobody accepted', function () {
        $idea = ($this->mk)('Idea rara', 'Canceled', $this->story);
        $idea->labels()->attach(Ideas::storyLabel($this->f['team'])->newQuery()->firstOrCreate(['team_id' => $this->f['team']->id, 'name' => Ideas::LABEL], ['color' => '#888888'])->id);

        ($this->client)()->get('/portal/proyectos/web-de-reservas')->assertDontSee('Idea rara')
            ->assertInertia(fn ($p) => $p->where('areas.0.stories.0.progress.total', 2));
    });

    it('keeps projects with only loose tasks as they were', function () {
        Issue::query()->where('project_id', $this->f['project']->id)->whereNotNull('parent_issue_id')->update(['parent_issue_id' => null]);
        $this->empty->labels()->detach();

        ($this->client)()->get('/portal/proyectos/web-de-reservas')
            ->assertInertia(fn ($p) => $p->has('areas', 0)->has('stories', 0)->has('tasks', 10));
    });
});

it('lists each group once in the team backlog, historias after their épica', function () {
    ($this->staff)()->get('/projects/web-de-reservas/backlog')->assertInertia(fn ($p) => $p
        ->where('epics', fn ($e) => collect($e)->pluck('title')->all() === ['Reservas online', 'Área clínica', 'Pedir cita', 'Recordatorios'])
        ->where('epics.1.is_area', true)->has('epics.1.children', 1)
        ->where('epics.2.area', 'Área clínica')->has('epics.2.children', 1)
        ->has('tasks', 1));
});

describe('offers', function () {
    it('takes whole historias: their tasks fold in and cannot go to another package', function () {
        ($this->staff)();
        $url = ($this->issuesUrl)($this->f['pkgA']);
        $this->put($url, ['issue_ids' => [$this->f['loose']->id, $this->t1->id, $this->t2->id]])->assertSessionHasNoErrors();
        $this->get("/offers/{$this->f['offer']->id}")->assertInertia(fn ($p) => $p
            ->where('offer.packages.0.stories.0.title', 'Pedir cita')
            ->where('offer.packages.0.stories.0.whole', false)
            ->where('offer.packages.0.stories.0.of', 3)
            ->where('offer.packages.0.stories.0.can_include', true)
            ->has('offer.packages.0.stories.0.tasks', 2));

        $this->put($url, ['issue_ids' => [$this->f['loose']->id, $this->t1->id, $this->t2->id, $this->story->id]])->assertSessionHasNoErrors();
        expect($this->f['pkgA']->issues()->pluck('issues.id')->sort()->values()->all())->toBe([$this->f['loose']->id, $this->story->id]);

        foreach ([$this->t2, $this->area] as $conflict) {
            $this->put(($this->issuesUrl)($this->f['pkgB']), ['issue_ids' => [$conflict->id]])->assertSessionHasErrors('issue_ids');
        }
        $this->get("/offers/{$this->f['offer']->id}")->assertInertia(fn ($p) => $p
            ->where('candidates', fn ($c) => collect($c)->where('taken', false)->pluck('title')->sort()->values()->all() === ['Recordatorios', 'suelta']));
    });

    it('can still edit a package that overlaps another one since its tasks were regrouped', function () {
        ($this->staff)();
        $this->f['pkgA']->issues()->sync([$this->story->id]);
        $this->f['loose']->update(['parent_issue_id' => null]);
        $this->f['pkgB']->issues()->sync([$this->f['child']->id, $this->f['loose']->id]);
        $this->f['loose']->update(['parent_issue_id' => $this->story->id]); // now inside pkgA's historia
        $url = ($this->issuesUrl)($this->f['pkgB']);

        $this->put($url, ['issue_ids' => [$this->f['child']->id, $this->f['loose']->id, $this->direct->id]])->assertSessionHasNoErrors();
        $this->put($url, ['issue_ids' => [$this->f['child']->id]])->assertSessionHasNoErrors();
        $this->put($url, ['issue_ids' => [$this->f['child']->id, $this->f['loose']->id]])->assertSessionHasErrors('issue_ids');
    });

    it('shows the client historias with summary and live progress, frozen as they were sent', function () {
        $this->f['pkgA']->issues()->sync([$this->story->id, $this->direct->id, $this->f['loose']->id]);
        sendOffer($this->f['offer']->fresh());
        $this->story->update(['title' => 'Otro título', 'client_summary' => 'Otro texto']);
        $this->t2->update(['workflow_state_id' => $this->f['states']['Done']->id]);
        ($this->mk)('cita4', 'Todo', $this->story);

        ($this->client)()->get('/portal/ofertas/2026-001')->assertOk()->assertDontSee('SECRETO')->assertDontSee('Otro t')
            ->assertInertia(fn ($p) => $p
                ->has('offer.packages.0.stories', 2)
                ->where('offer.packages.0.stories.0', fn ($s) => $s['title'] === 'Pedir cita'
                    && $s['summary'] === 'Tus pacientes piden cita solos.' && $s['area'] === 'Área clínica' && $s['partial_of'] === null
                    && collect($s['progress'])->all() === ['total' => 3, 'completed' => 2, 'percent' => 66]
                    && collect($s['tasks'])->pluck('title')->all() === ['cita1', 'cita2', 'cita3', 'cita4']
                    && collect($s['tasks'][0])->keys()->all() === ['title', 'state'])
                ->where('offer.packages.0.tasks.0.title', 'Exportar PDF')
                ->where('offer.packages.1.stories.0.title', 'Reservas online'));
    });

    it('says when only part of a historia is in', function () {
        $this->f['pkgA']->issues()->sync([$this->t2->id]);
        sendOffer($this->f['offer']->fresh());

        ($this->client)()->get('/portal/ofertas/2026-001')->assertInertia(fn ($p) => $p
            ->where('offer.packages.0.stories.0.partial_of', 3)
            ->where('offer.packages.0.stories.0.progress', ['total' => 1, 'completed' => 0, 'percent' => 0]));
    });

    it('still shows offers sent before historias existed', function () {
        sendOffer($this->f['offer']);
        foreach (['pkgA', 'pkgB'] as $k) {
            $this->f[$k]->update(['snapshot' => collect($this->f[$k]->fresh()->snapshot)->except(['stories', 'tasks'])->all()]);
        }

        ($this->client)()->get('/portal/ofertas/2026-001')->assertOk()->assertInertia(fn ($p) => $p
            ->has('offer.packages.1.stories', 0)
            ->where('offer.packages.1.tasks.0.title', 'Formulario de cita'));
    });

    it('measures and blocks the tasks of a historia, not just the historia', function () {
        $this->f['pkgB']->issues()->sync([$this->story->id]);
        sendOffer($this->f['offer']->fresh());
        $plan = fn () => app(DevelopmentPlan::class)->forWorkspace($this->f['workspace'])->firstWhere('id', $this->f['pkgB']->id);
        $this->f['pkgB']->update(['status' => 'accepted', 'decided_at' => now()]);

        expect($plan()['progress'])->toBe(['total' => 3, 'completed' => 1])
            ->and($plan()['status'])->toBe('blocked')
            ->and(app(DevelopmentPlan::class)->blockerFor($this->t2)?->id)->toBe($this->f['pkgA']->id)
            ->and(app(DevelopmentPlan::class)->blockerFor($this->direct))->toBeNull();

        // Closing the historia does not finish it: its tasks do.
        $this->story->update(['workflow_state_id' => $this->f['states']['Done']->id]);
        expect($plan()['status'])->toBe('blocked');
        $this->t2->update(['workflow_state_id' => $this->f['states']['Done']->id]);
        expect($plan()['status'])->toBe('done');

        AimsServer::actingAs($this->f['user'])->tool(OffersGet::class, ['offer' => '2026-001'])->assertOk()->assertSee('"total":3');
    });

    it('explains why a task of a whole historia cannot be taken out alone', function () {
        $this->f['pkgA']->issues()->sync([$this->story->id]);

        AimsServer::actingAs($this->f['user'])->tool(OffersPackagesUpdate::class, ['offer' => '2026-001', 'package' => '1', 'remove_issues' => [$this->t2->identifier()]])
            ->assertHasErrors(['porque su historia está entera']);
        AimsServer::actingAs($this->f['user'])->tool(OffersPackagesUpdate::class, ['offer' => '2026-001', 'package' => '1', 'add_issues' => [$this->f['loose']->identifier()]])
            ->assertOk()->assertSee('1 historia, 4 tareas');
    });
});

describe('stories-save', function () {
    it('creates a historia and moves many tasks into it at once', function () {
        AimsServer::actingAs($this->f['user'])->tool(StoriesSave::class, [
            'project_slug' => 'web-de-reservas', 'title' => 'Descargar informes', 'client_summary' => 'Descargas tus datos cuando quieras.',
            'epic' => $this->area->identifier(), 'tasks' => [$this->f['loose']->identifier(), $this->t1->identifier(), $this->direct->identifier()],
        ])->assertOk()->assertSee('con 3 tareas')->assertSee($this->story->identifier());

        $new = Issue::query()->where('title', 'Descargar informes')->sole();
        expect($new->parent_issue_id)->toBe($this->area->id)->and($new->labels->pluck('name')->all())->toBe(['Historia'])
            ->and($new->children()->count())->toBe(3);

        AimsServer::actingAs($this->f['user'])->tool(StoriesSave::class, ['story' => $new->identifier(), 'client_summary' => 'Mejor.', 'tasks' => [$this->t2->identifier()]])->assertOk();
        expect($new->fresh()->client_summary)->toBe('Mejor.')->and($new->fresh()->title)->toBe('Descargar informes')->and($new->children()->count())->toBe(4);
    });

    it('changes nothing when something does not fit', function () {
        $call = fn (array $a) => AimsServer::actingAs($this->f['user'])->tool(StoriesSave::class, $a);
        $new = ['project_slug' => 'web-de-reservas', 'title' => 'X', 'client_summary' => 'Y'];
        $before = Issue::query()->withoutGlobalScopes()->count();

        $call([...$new, 'tasks' => [$this->f['loose']->identifier(), $this->f['foreign']->identifier()]])->assertHasErrors(['es de otro proyecto']);
        $call([...$new, 'tasks' => ['ENG-999']])->assertHasErrors(['not found']);
        $call([...$new, 'epic' => $this->story->identifier(), 'tasks' => [$this->area->identifier()]])->assertHasErrors(['está por encima']);
        $call(['story' => $this->story->identifier(), 'tasks' => [$this->area->identifier()]])->assertHasErrors(['ya cuelga de esta']);
        $call(['project_slug' => 'web-de-reservas', 'title' => 'X'])->assertHasErrors();
        AimsServer::actingAs(addMember($this->f, 'guest'))->tool(StoriesSave::class, $new)->assertHasErrors(['Los invitados']);
        AimsServer::actingAs($this->f['user'])->tool(IssuesUpdate::class, ['identifier' => $this->area->identifier(), 'parent' => $this->t1->identifier(), 'skip_plan' => true])
            ->assertHasErrors(['ya cuelga de esta']);

        expect(Issue::query()->withoutGlobalScopes()->count())->toBe($before)->and($this->f['loose']->fresh()->parent_issue_id)->toBeNull();
    });
});
