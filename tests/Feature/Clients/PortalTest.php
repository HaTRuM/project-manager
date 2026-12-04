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
                ->where('projects.0.progress.total', 3)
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
                ->has('epics', 1)
                ->where('epics.0.title', 'Reservas online')
                ->has('epics.0.children', 1)
                ->where('epics.0.children.0.title', 'Formulario de cita')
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
