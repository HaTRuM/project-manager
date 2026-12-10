<?php

declare(strict_types=1);

use App\Modules\Clients\Models\OfferPackage;
use App\Modules\Issues\Models\Comment;

beforeEach(function () {
    $this->f = makeOfferFixture();
    sendOffer($this->f['offer']);
    $this->start = "/clients/{$this->f['client']->id}/preview";
});

it('shows a teammate the portal of that client only, and goes back to the panel', function () {
    $this->actingAs($this->f['user']);
    $this->get('/portal')->assertRedirect('/issues');
    $this->post($this->start)->assertRedirect('/portal');

    $this->get('/portal')->assertOk()->assertInertia(fn ($p) => $p->component('portal/Home')
        ->where('client.name', 'Clínica Ejemplo SL')->has('projects', 1)
        ->where('portal_preview.client_id', $this->f['client']->id)
        ->where('portal_preview.contact_name', $this->f['contact']->name));
    $this->get('/portal/proyectos/web-de-reservas')->assertOk();
    $this->get('/portal/ofertas/2026-001')->assertOk();
    $this->get("/portal/tareas/{$this->f['loose']->identifier()}")->assertOk();
    $this->get("/portal/tareas/{$this->f['foreign']->identifier()}")->assertNotFound();
    $this->get('/portal/proyectos/interno')->assertNotFound();

    // Still themselves everywhere else.
    $this->assertAuthenticatedAs($this->f['user']);
    $this->get('/clients')->assertOk();

    $this->delete($this->start)->assertRedirect("/clients/{$this->f['client']->id}");
    $this->get('/portal')->assertRedirect('/issues');
});

it('shows comments as the client reads them', function () {
    foreach ([['user', 'client', 'Del equipo'], ['contact', 'client', 'Del cliente'], ['user', 'internal', 'Secreto interno']] as [$who, $visibility, $body]) {
        Comment::query()->create(['issue_id' => $this->f['loose']->id, 'user_id' => $this->f[$who]->id, 'body' => $body, 'visibility' => $visibility]);
    }
    $this->actingAs($this->f['user'])->post($this->start);

    $this->get("/portal/tareas/{$this->f['loose']->identifier()}")->assertDontSee('Secreto interno')
        ->assertInertia(fn ($p) => $p->has('comments', 2)->where('comments.0.is_mine', false)->where('comments.1.is_mine', true));
});

it('never writes or decides for the client', function () {
    $this->actingAs($this->f['user'])->post($this->start);
    $pkg = $this->f['pkgA'];

    $this->post("/portal/ofertas/2026-001/paquetes/{$pkg->id}/aceptar")->assertRedirect();
    $this->post("/portal/ofertas/2026-001/paquetes/{$pkg->id}/rechazar")->assertRedirect();
    $this->post("/portal/tareas/{$this->f['loose']->identifier()}/comentarios", ['body' => 'Hola'])->assertRedirect();

    expect($pkg->fresh()->status)->toBe(OfferPackage::PENDING)
        ->and(Comment::query()->count())->toBe(0);
});

it('is not for guests, other workspaces, archived clients or client contacts', function () {
    $this->actingAs(addMember($this->f, 'guest'))->post($this->start)->assertForbidden();
    $this->actingAs($this->f['contact'])->post("/clients/{$this->f['otherClient']->id}/preview")->assertForbidden();
    $this->actingAs($this->f['contact'])->withSession(['portal_preview_client_id' => $this->f['otherClient']->id])
        ->get('/portal')->assertInertia(fn ($p) => $p->where('client.name', 'Clínica Ejemplo SL')->missing('portal_preview'));

    $mine = $this->f['client'];
    $other = makeWorkspaceFixture(['team' => ['key' => 'OTR']]);
    $this->flushSession();
    $this->actingAs($other['user'])->post("/clients/{$mine->id}/preview")->assertNotFound();
    $this->withSession(['portal_preview_client_id' => $mine->id])->get('/portal')->assertRedirect('/issues');
});

it('ends when the role is lost or the client is archived', function () {
    $member = addMember($this->f, 'member');
    $this->actingAs($member)->post($this->start)->assertRedirect('/portal');
    $this->f['client']->update(['archived_at' => now()]);
    $this->get('/portal')->assertRedirect('/issues');
    $this->post($this->start)->assertStatus(409);
});
