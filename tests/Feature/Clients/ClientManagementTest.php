<?php

declare(strict_types=1);

use App\Modules\Clients\Models\Client;
use App\Modules\Clients\Models\ClientInvitation;
use App\Modules\Clients\Notifications\ClientInvitationNotification;
use App\Modules\Issues\Models\Comment;
use App\Modules\Projects\Models\Project;
use App\Support\Passport\PersonalTokens;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    $this->f = makeClientFixture();
    $this->actingAs($this->f['user'])->withSession(['current_workspace_id' => $this->f['workspace']->id]);
});

describe('clients index', function () {
    it('lists the workspace clients with their display name', function () {
        $other = makeWorkspaceFixture();
        Client::query()->create(['workspace_id' => $other['workspace']->id, 'type' => 'empresa', 'company_name' => 'Ajena SA', 'email' => 'x@ajena.test']);
        app()->instance('current.workspace', $this->f['workspace']);

        $this->get('/clients')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('clients/Index')
                ->has('clients', 2)
                ->where('clients.0.name', 'Ana Pérez')
                ->where('clients.1.name', 'Clínica Ejemplo SL')
                ->where('clients.1.projects_count', 1)
                ->where('clients.1.contacts_count', 1)
            );
    });
});

describe('creating clients', function () {
    it('creates a person with first and last name', function () {
        $this->post('/clients', [
            'type' => 'persona', 'first_name' => 'Luis', 'last_name' => 'García Ruiz', 'email' => 'luis@example.test',
        ])->assertRedirect();

        $c = Client::query()->where('email', 'luis@example.test')->sole();
        expect($c->displayName())->toBe('Luis García Ruiz')
            ->and($c->workspace_id)->toBe($this->f['workspace']->id);
    });

    it('creates a company with its razón social', function () {
        $this->post('/clients', [
            'type' => 'empresa', 'company_name' => 'Dermo SL', 'tax_id' => 'B12345678', 'email' => 'info@dermo.test',
        ])->assertRedirect();

        expect(Client::query()->where('company_name', 'Dermo SL')->exists())->toBeTrue();
    });

    it('requires the name fields that match the type', function () {
        $this->post('/clients', ['type' => 'persona', 'email' => 'a@b.test'])
            ->assertSessionHasErrors(['first_name', 'last_name']);
        $this->post('/clients', ['type' => 'empresa', 'email' => 'a@b.test'])
            ->assertSessionHasErrors(['company_name']);
    });

    it('rejects a duplicate email in the same workspace', function () {
        $this->post('/clients', ['type' => 'empresa', 'company_name' => 'Otra', 'email' => 'contacto@clinica.test'])
            ->assertSessionHasErrors('email');
    });

    it('is not allowed for guests', function () {
        $guest = addMember($this->f, 'guest');

        $this->actingAs($guest)
            ->post('/clients', ['type' => 'empresa', 'company_name' => 'X', 'email' => 'x@x.test'])
            ->assertForbidden();
    });
});

describe('client detail and updates', function () {
    it('shows a client of the workspace', function () {
        $this->get('/clients/'.$this->f['client']->id)
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('clients/Show')
                ->where('client.name', 'Clínica Ejemplo SL')
                ->has('projects', 1)
                ->has('contacts', 1)
            );
    });

    it('404s for a client of another workspace', function () {
        $other = makeWorkspaceFixture();
        $foreign = Client::query()->create(['workspace_id' => $other['workspace']->id, 'type' => 'empresa', 'company_name' => 'Ajena', 'email' => 'a@a.test']);
        app()->instance('current.workspace', $this->f['workspace']);

        $this->get('/clients/'.$foreign->id)->assertNotFound();
        $this->patch('/clients/'.$foreign->id, ['type' => 'empresa', 'company_name' => 'Hack', 'email' => 'a@a.test'])->assertNotFound();
    });

    it('updates the client data', function () {
        $this->patch('/clients/'.$this->f['client']->id, [
            'type' => 'empresa', 'company_name' => 'Clínica Renombrada SL', 'email' => 'contacto@clinica.test',
        ])->assertRedirect();

        expect($this->f['client']->fresh()->company_name)->toBe('Clínica Renombrada SL');
    });

    it('assigns and unassigns a project of the workspace', function () {
        $internal = $this->f['internalProject'];

        $this->put('/clients/'.$this->f['client']->id.'/projects/'.$internal->id)->assertRedirect();
        expect($internal->fresh()->client_id)->toBe($this->f['client']->id);

        $this->delete('/clients/'.$this->f['client']->id.'/projects/'.$internal->id)->assertRedirect();
        expect($internal->fresh()->client_id)->toBeNull();
    });

    it('cannot assign a project of another workspace', function () {
        $other = makeWorkspaceFixture();
        $foreignProject = Project::query()->create([
            'workspace_id' => $other['workspace']->id, 'name' => 'Ajeno', 'slug' => 'ajeno', 'state' => 'started',
        ]);
        app()->instance('current.workspace', $this->f['workspace']);

        $this->put('/clients/'.$this->f['client']->id.'/projects/'.$foreignProject->id)->assertNotFound();
        expect($foreignProject->fresh()->client_id)->toBeNull();
    });
});

describe('inviting client contacts', function () {
    it('sends an invitation with a hashed token', function () {
        Notification::fake();

        $this->post('/clients/'.$this->f['client']->id.'/invitations', ['email' => 'gerente@clinica.test'])
            ->assertRedirect();

        $inv = ClientInvitation::query()->where('email', 'gerente@clinica.test')->sole();
        expect($inv->token_hash)->toHaveLength(64)
            ->and($inv->expires_at->isFuture())->toBeTrue();

        Notification::assertSentOnDemand(
            ClientInvitationNotification::class,
            function (ClientInvitationNotification $n, array $channels, object $notifiable) use ($inv) {
                return $notifiable->routes['mail'] === 'gerente@clinica.test'
                    && ClientInvitation::hashToken($n->token) === $inv->token_hash;
            },
        );
    });

    it('refuses to invite an email that already has a staff account', function () {
        Notification::fake();

        $this->post('/clients/'.$this->f['client']->id.'/invitations', ['email' => $this->f['user']->email])
            ->assertSessionHasErrors('email');

        Notification::assertNothingSent();
    });

    it('is only allowed for owners and admins', function () {
        $member = addMember($this->f, 'member');

        $this->actingAs($member)
            ->post('/clients/'.$this->f['client']->id.'/invitations', ['email' => 'x@clinica.test'])
            ->assertForbidden();
    });

    it('revokes a contact\'s access but keeps their comments', function () {
        $contact = $this->f['contact'];
        Comment::query()->create([
            'issue_id' => $this->f['loose']->id, 'user_id' => $contact->id, 'body' => 'hola', 'visibility' => 'client',
        ]);

        $this->delete('/clients/'.$this->f['client']->id.'/contacts/'.$contact->id)
            ->assertRedirect();

        expect($contact->fresh()->disabled_at)->not->toBeNull()
            ->and(Comment::query()->where('user_id', $contact->id)->count())->toBe(1);

        $this->actingAs($contact->fresh())->get('/portal')->assertForbidden();
    });

    it('signs a revoked contact out of every session and token', function () {
        usePassportTestKeys();
        config(['session.driver' => 'database']);
        $contact = $this->f['contact'];
        DB::table('sessions')->insert([
            'id' => str_repeat('s', 40), 'user_id' => $contact->id, 'ip_address' => '10.0.0.1',
            'user_agent' => 'test', 'payload' => base64_encode(serialize([])), 'last_activity' => time(),
        ]);
        app(PersonalTokens::class)->ensureClient();
        $tokenId = $contact->createToken('portal', ['mcp'])->getToken()->getKey();
        DB::table('oauth_refresh_tokens')->insert([
            'id' => str_repeat('r', 80), 'access_token_id' => $tokenId, 'revoked' => false, 'expires_at' => now()->addMonth(),
        ]);

        $this->delete('/clients/'.$this->f['client']->id.'/contacts/'.$contact->id)->assertRedirect();

        expect(DB::table('sessions')->where('user_id', $contact->id)->exists())->toBeFalse()
            ->and(DB::table('oauth_access_tokens')->where('user_id', $contact->id)->where('revoked', false)->exists())->toBeFalse()
            ->and(DB::table('oauth_refresh_tokens')->where('access_token_id', $tokenId)->value('revoked'))->toBeTruthy();
    });

    it('cannot revoke a staff user through the contacts endpoint', function () {
        $this->delete('/clients/'.$this->f['client']->id.'/contacts/'.$this->f['user']->id)
            ->assertNotFound();

        expect($this->f['user']->fresh()->disabled_at)->toBeNull();
    });
});
