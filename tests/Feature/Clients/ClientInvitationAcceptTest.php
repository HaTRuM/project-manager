<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Clients\Models\ClientInvitation;
use App\Modules\Workspaces\Models\WorkspaceMember;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    $this->f = makeClientFixture();
    $this->token = 'tok_'.str_repeat('a', 40);
    $this->inv = ClientInvitation::query()->create([
        'client_id' => $this->f['client']->id,
        'email' => 'gerente@clinica.test',
        'token_hash' => ClientInvitation::hashToken($this->token),
        'invited_by_user_id' => $this->f['user']->id,
        'expires_at' => now()->addDays(7),
    ]);
});

it('shows the acceptance form to a guest with a valid token', function () {
    $this->get('/portal/invitacion/'.$this->token)
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('portal/AcceptInvitation')
            ->where('email', 'gerente@clinica.test')
            ->where('client_name', 'Clínica Ejemplo SL')
        );
});

it('creates a verified client contact, signs them in and opens the portal', function () {
    $this->post('/portal/invitacion/'.$this->token, [
        'name' => 'Gerente Clínica',
        'password' => 'una-clave-larga-123',
        'password_confirmation' => 'una-clave-larga-123',
    ])->assertRedirect('/portal');

    $user = User::query()->where('email', 'gerente@clinica.test')->sole();
    expect($user->client_id)->toBe($this->f['client']->id)
        ->and($user->email_verified_at)->not->toBeNull()
        ->and($this->inv->fresh()->accepted_at)->not->toBeNull();
    $this->assertAuthenticatedAs($user);
    expect(WorkspaceMember::query()->where('user_id', $user->id)->exists())->toBeFalse();
});

it('cannot be used twice', function () {
    $payload = ['name' => 'G', 'password' => 'una-clave-larga-123', 'password_confirmation' => 'una-clave-larga-123'];
    $this->post('/portal/invitacion/'.$this->token, $payload);
    auth()->logout();

    $this->get('/portal/invitacion/'.$this->token)->assertNotFound();
    $this->post('/portal/invitacion/'.$this->token, $payload)->assertNotFound();
});

it('rejects expired and unknown tokens', function () {
    $this->inv->update(['expires_at' => now()->subMinute()]);

    $this->get('/portal/invitacion/'.$this->token)->assertNotFound();
    $this->get('/portal/invitacion/otro-token')->assertNotFound();
});

it('never takes over an existing account with the same email', function () {
    $existing = User::factory()->create(['email' => 'gerente@clinica.test']);

    $this->post('/portal/invitacion/'.$this->token, [
        'name' => 'X', 'password' => 'una-clave-larga-123', 'password_confirmation' => 'una-clave-larga-123',
    ])->assertSessionHasErrors('email');

    expect($existing->fresh()->client_id)->toBeNull();
    $this->assertGuest();
});
