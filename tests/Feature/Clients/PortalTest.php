<?php

declare(strict_types=1);

use App\Modules\Issues\Models\Comment;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    $this->f = makeClientFixture();
    // A real client session has no workspace bound; test it that way.
    app()->forgetInstance('current.workspace');
});

describe('portal home', function () {
    it('lists only the projects of the contact\'s client', function () {
        $this->actingAs($this->f['contact'])
            ->get('/portal')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('portal/Home')
                ->where('client.name', 'Clínica Ejemplo SL')
                ->has('projects', 1)
                ->where('projects.0.slug', 'web-de-reservas')
                ->where('projects.0.progress.total', 2) // the épica is not one more task
            );
    });

    it('works for a real client session, with no workspace bound', function () {
        // In production nothing binds `current.workspace` for a client: the
        // test fixture does, which once hid a /portal <-> /onboarding loop.
        app()->forgetInstance('current.workspace');

        $this->actingAs($this->f['contact'])->get('/portal')->assertOk();
        $this->actingAs($this->f['contact'])->get('/dashboard')->assertRedirect('/portal');
    });

    it('sends staff users back to the app', function () {
        $this->actingAs($this->f['user'])->get('/portal')->assertRedirect('/issues');
    });

    it('locks out contacts of an archived client', function () {
        $this->f['client']->update(['archived_at' => now()]);

        $this->actingAs($this->f['contact'])->get('/portal')->assertForbidden();
    });
});

describe('portal project backlog', function () {
    it('groups the backlog by épica, with loose tasks apart', function () {
        $this->actingAs($this->f['contact'])
            ->get('/portal/proyectos/web-de-reservas')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('portal/Project')
                ->where('project.name', 'Web de reservas')
                ->has('areas', 0)
                ->has('stories', 1)
                ->where('stories.0.title', 'Reservas online')
                ->has('stories.0.tasks', 1)
                ->where('stories.0.tasks.0.title', 'Formulario de cita')
                ->has('tasks', 1)
                ->where('tasks.0.title', 'Exportar PDF')
            );
    });

    it('does not show another client\'s project', function () {
        $this->actingAs($this->f['contact'])->get('/portal/proyectos/app-de-ana')->assertNotFound();
    });

    it('does not show an internal project', function () {
        $this->actingAs($this->f['contact'])->get('/portal/proyectos/interno')->assertNotFound();
    });
});

describe('portal task detail', function () {
    it('shows the task with client-visible comments only', function () {
        $task = $this->f['loose'];
        Comment::query()->create(['issue_id' => $task->id, 'user_id' => $this->f['user']->id, 'body' => 'nota interna', 'visibility' => 'internal']);
        Comment::query()->create(['issue_id' => $task->id, 'user_id' => $this->f['user']->id, 'body' => 'hola cliente', 'visibility' => 'client']);

        $this->actingAs($this->f['contact'])
            ->get('/portal/tareas/'.$task->identifier())
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('portal/Task')
                ->where('task.title', 'Exportar PDF')
                ->has('comments', 1)
                ->where('comments.0.body', 'hola cliente')
                ->where('comments.0.is_mine', false)
            );
    });

    it('exposes only an allow-list of task fields', function () {
        $this->actingAs($this->f['contact'])
            ->get('/portal/tareas/'.$this->f['child']->identifier())
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('task', fn ($task) => collect($task)->keys()->sort()->values()->all() === [
                    'description', 'epic', 'identifier', 'project', 'state', 'title', 'updated_at',
                ])
                ->where('task.epic.title', 'Reservas online')
            );
    });

    it('shows the client summary, never the internal description', function () {
        $this->f['child']->update(['description' => 'Nota interna: el agente usará Redis', 'client_summary' => 'Ya puedes pedir cita desde la web.']);

        $this->actingAs($this->f['contact'])
            ->get('/portal/tareas/'.$this->f['child']->identifier())
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('task.description', 'Ya puedes pedir cita desde la web.'))
            ->assertDontSee('Redis');

        $this->f['child']->update(['client_summary' => null]);
        $this->actingAs($this->f['contact'])
            ->get('/portal/tareas/'.$this->f['child']->identifier())
            ->assertInertia(fn (AssertableInertia $page) => $page->where('task.description', null))
            ->assertDontSee('Redis');
    });

    it('does not leak an épica that belongs to another project', function () {
        $this->f['loose']->update(['parent_issue_id' => $this->f['internal']->id]);

        $this->actingAs($this->f['contact'])
            ->get('/portal/tareas/'.$this->f['loose']->identifier())
            ->assertInertia(fn (AssertableInertia $page) => $page->where('task.epic', null));
    });

    it('hides tasks of other clients and of internal projects', function () {
        $this->actingAs($this->f['contact'])->get('/portal/tareas/'.$this->f['foreign']->identifier())->assertNotFound();
        $this->actingAs($this->f['contact'])->get('/portal/tareas/'.$this->f['internal']->identifier())->assertNotFound();
    });

    it('lets the client comment, always visible to the client', function () {
        $task = $this->f['loose'];

        $this->actingAs($this->f['contact'])
            ->post('/portal/tareas/'.$task->identifier().'/comentarios', ['body' => '¿Para cuándo?'])
            ->assertRedirect();

        $comment = Comment::query()->where('issue_id', $task->id)->sole();
        expect($comment->body)->toBe('¿Para cuándo?')
            ->and($comment->visibility)->toBe('client')
            ->and($comment->user_id)->toBe($this->f['contact']->id);
    });

    it('refuses comments on tasks the client cannot see', function () {
        $this->actingAs($this->f['contact'])
            ->post('/portal/tareas/'.$this->f['foreign']->identifier().'/comentarios', ['body' => 'x'])
            ->assertNotFound();

        expect(Comment::query()->count())->toBe(0);
    });
});

describe('épica delivery dates', function () {
    it('shows the client when each épica is due, and when it was finished', function () {
        $epic = $this->f['epic'];
        $url = '/portal/proyectos/web-de-reservas';
        $this->actingAs($this->f['contact']);
        $this->get($url)->assertInertia(fn ($p) => $p->where('stories.0.delivery', null));

        $epic->update(['due_date' => '2027-01-15']);
        $this->get($url)->assertInertia(fn ($p) => $p->where('stories.0.delivery', ['date' => '2027-01-15', 'done' => false]));
        $this->get("/portal/tareas/{$epic->identifier()}")->assertInertia(fn ($p) => $p->where('group.delivery.date', '2027-01-15'));

        $epic->update(['workflow_state_id' => $this->f['states']['Done']->id, 'completed_at' => '2027-01-10 10:00:00']);
        // Closed, but it still has work to do: not finished for the client.
        $this->get($url)->assertInertia(fn ($p) => $p->where('stories.0.delivery', null)->where('stories.0.status', 'En curso'));
        $this->f['child']->update(['workflow_state_id' => $this->f['states']['Done']->id]);
        // All its tasks done but not closed yet: no date still to come.
        $epic->update(['workflow_state_id' => $this->f['states']['Todo']->id]);
        $this->get($url)->assertInertia(fn ($p) => $p->where('stories.0.delivery', null)->where('stories.0.status', 'Terminada'));
        $epic->update(['workflow_state_id' => $this->f['states']['Done']->id]);
        $this->get($url)->assertInertia(fn ($p) => $p->where('stories.0.delivery', ['date' => '2027-01-10', 'done' => true]));

        $epic->update(['workflow_state_id' => $this->f['states']['Canceled']->id]);
        $this->get($url)->assertInertia(fn ($p) => $p->where('stories.0.delivery', null));
    });

    it('keeps the dates of single tasks internal', function () {
        $this->f['child']->update(['due_date' => '2027-02-03']);
        $this->f['loose']->update(['due_date' => '2027-02-04']);
        $this->actingAs($this->f['contact']);

        $this->get('/portal/proyectos/web-de-reservas')->assertDontSee('2027-02-03')->assertDontSee('2027-02-04');
        foreach (['child', 'loose'] as $t) {
            $this->get("/portal/tareas/{$this->f[$t]->identifier()}")->assertDontSee('2027-02-0')
                ->assertInertia(fn ($p) => $p->where('group', null));
        }
    });

    it('tells the team which dates the client sees', function () {
        app()->instance('current.workspace', $this->f['workspace']);
        $this->actingAs($this->f['user']);
        $this->patch("/issues/{$this->f['epic']->identifier()}", ['due_date' => '2027-01-15'])->assertRedirect();

        $this->get('/projects/web-de-reservas/backlog')->assertInertia(fn ($p) => $p
            ->where('epics.0.due_date', '2027-01-15')->where('epics.0.client_sees_due_date', true));
        $this->get("/issues/{$this->f['epic']->identifier()}")->assertInertia(fn ($p) => $p->where('issue.client_sees_due_date', true));
        $this->get("/issues/{$this->f['loose']->identifier()}")->assertInertia(fn ($p) => $p->where('issue.client_sees_due_date', false));
        $this->get("/issues/{$this->f['internal']->identifier()}")->assertInertia(fn ($p) => $p->where('issue.client_sees_due_date', false));
    });
});
