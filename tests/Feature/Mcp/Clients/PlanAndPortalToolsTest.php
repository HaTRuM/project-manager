<?php

declare(strict_types=1);

use App\Mcp\Servers\AimsServer;
use App\Models\User;
use App\Modules\Clients\Mcp\Tools\ClientsInvite;
use App\Modules\Clients\Mcp\Tools\ClientsRevokeContact;
use App\Modules\Clients\Mcp\Tools\PlanReorder;
use App\Modules\Clients\Models\Client;
use App\Modules\Clients\Models\ClientInvitation;
use App\Modules\Clients\Models\Offer;
use App\Modules\Clients\Notifications\ClientInvitationNotification;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;

if (! function_exists('mcpToolJson')) {
    function mcpToolJson(object $response): array
    {
        $method = new ReflectionMethod($response, 'content');
        $method->setAccessible(true);

        return json_decode(implode('', $method->invoke($response)), true) ?: [];
    }
}

function planTool(User $user, string $tool, array $args): array
{
    return mcpToolJson(AimsServer::actingAs($user)->tool($tool, $args)->assertOk()->assertHasNoErrors());
}

/** Sends the fixture offer and has the client accept both packages. */
function acceptAll(array $f, bool $withDependency = true): void
{
    if (! $withDependency) {
        $f['pkgB']->dependencies()->detach();
    }
    sendOffer($f['offer']);
    foreach ([$f['pkgA'], $f['pkgB']] as $p) {
        $p->update(['status' => 'accepted', 'decided_at' => now()]);
    }
}

beforeEach(function () {
    $this->f = makeOfferFixture();
    Notification::fake();
});

describe('plan-reorder', function () {
    it('puts the named packages first and keeps the rest after them', function () {
        acceptAll($this->f, withDependency: false);

        $body = planTool($this->f['user'], PlanReorder::class, ['packages' => ['Citas online']]);

        expect(array_column($body['packages'], 'title'))->toBe(['Citas online', 'Exportaciones'])
            ->and($body['summary'])->toBe('Plan reordenado: 1. Citas online; 2. Exportaciones.')
            ->and($this->f['pkgB']->fresh()->dev_priority)->toBe(1)
            ->and($this->f['pkgA']->fresh()->dev_priority)->toBe(2);

        // Numbers are plan-get's: "2" is now Exportaciones.
        $body = planTool($this->f['user'], PlanReorder::class, ['packages' => ['2']]);
        expect(array_column($body['packages'], 'title'))->toBe(['Exportaciones', 'Citas online']);
    });

    it('says so when dependencies override the order asked for', function () {
        acceptAll($this->f);

        $body = planTool($this->f['user'], PlanReorder::class, ['packages' => ['Citas', 'Exportaciones']]);

        expect(array_column($body['packages'], 'title'))->toBe(['Exportaciones', 'Citas online'])
            ->and($body['summary'])->toContain('Las dependencias obligan');
    });

    it('only reorders accepted packages of its own workspace and never guesses', function () {
        acceptAll($this->f, withDependency: false);

        $other = makeWorkspaceFixture(['team' => ['key' => 'OTR']]);
        $client = Client::query()->create(['workspace_id' => $other['workspace']->id, 'type' => 'empresa', 'company_name' => 'Ajena', 'email' => 'a@a.test']);
        $offer = Offer::query()->create(['workspace_id' => $other['workspace']->id, 'client_id' => $client->id, 'number' => '2026-001', 'title' => 'Ajena', 'vat_rate' => 21, 'status' => 'sent', 'created_by_user_id' => $other['user']->id]);
        $foreign = $offer->packages()->create(['title' => 'Paquete ajeno', 'price_cents' => 1, 'position' => 1, 'status' => 'accepted']);

        AimsServer::actingAs($this->f['user'])->tool(PlanReorder::class, ['packages' => ['Paquete ajeno']])
            ->assertHasErrors(['Ningún paquete del plan coincide con «Paquete ajeno»']);
        AimsServer::actingAs($this->f['user'])->tool(PlanReorder::class, ['packages' => ['clinica']])
            ->assertHasErrors(['Varios paquetes del plan coinciden con «clinica»']);
        AimsServer::actingAs($this->f['user'])->tool(PlanReorder::class, ['packages' => ['5']])
            ->assertHasErrors(['no hay un 5']);

        expect($foreign->fresh()->dev_priority)->toBeNull()
            ->and($this->f['pkgA']->fresh()->dev_priority)->toBeNull();
    });

    it('refuses guests', function () {
        acceptAll($this->f);

        AimsServer::actingAs(addMember($this->f, 'guest'))->tool(PlanReorder::class, ['packages' => ['Citas']])
            ->assertHasErrors(['Los invitados no pueden hacer esto']);
    });
});

describe('clients-invite', function () {
    it('previews the invitation and sends nothing without confirm', function () {
        AimsServer::actingAs($this->f['user'])->tool(ClientsInvite::class, ['client' => 'clinica', 'email' => 'Dra@Clinica.test'])
            ->assertHasErrors(['No se ha enviado nada. Se enviaría por email una invitación al portal de «Clínica Ejemplo SL» a dra@clinica.test (el enlace caduca en 7 días']);

        expect(ClientInvitation::query()->count())->toBe(0);
        Notification::assertNothingSent();
    });

    it('invites with confirm, like the web', function () {
        $body = planTool($this->f['user'], ClientsInvite::class, ['client' => 'clinica', 'email' => 'dra@clinica.test', 'confirm' => true]);

        expect($body)->toMatchArray(['client' => 'Clínica Ejemplo SL', 'email' => 'dra@clinica.test', 'expires_in_days' => 7]);
        $invitation = ClientInvitation::query()->sole();
        expect($invitation->client_id)->toBe($this->f['client']->id)
            ->and($invitation->invited_by_user_id)->toBe($this->f['user']->id);
        Notification::assertSentOnDemand(ClientInvitationNotification::class,
            fn ($n, array $channels, AnonymousNotifiable $notifiable) => $notifiable->routes['mail'] === 'dra@clinica.test');
    });

    it('refuses an address that already has an account', function () {
        AimsServer::actingAs($this->f['user'])->tool(ClientsInvite::class, ['client' => 'clinica', 'email' => 'portal@clinica.test', 'confirm' => true])
            ->assertHasErrors(['Ya existe una cuenta con ese email']);
        Notification::assertNothingSent();
    });

    it('is for admins only and never reaches another workspace\'s client', function () {
        foreach (['member', 'guest'] as $role) {
            AimsServer::actingAs(addMember($this->f, $role))->tool(ClientsInvite::class, ['client' => 'clinica', 'email' => 'x@x.test', 'confirm' => true])
                ->assertHasErrors(['Solo los administradores del espacio pueden hacer esto']);
        }
        planTool(addMember($this->f, 'admin'), ClientsInvite::class, ['client' => 'ana', 'email' => 'y@y.test', 'confirm' => true]);

        $other = makeWorkspaceFixture();
        Client::query()->create(['workspace_id' => $other['workspace']->id, 'type' => 'empresa', 'company_name' => 'Ajena', 'email' => 'a@a.test']);
        AimsServer::actingAs($this->f['user'])->tool(ClientsInvite::class, ['client' => 'Ajena', 'email' => 'z@z.test', 'confirm' => true])
            ->assertHasErrors(['Ningún cliente coincide con «Ajena»']);

        expect(ClientInvitation::query()->pluck('email')->all())->toBe(['y@y.test']);
    });
});

describe('clients-revoke-contact', function () {
    it('previews, then revokes with confirm', function () {
        AimsServer::actingAs($this->f['user'])->tool(ClientsRevokeContact::class, ['client' => 'clinica', 'contact' => 'portal@clinica.test'])
            ->assertHasErrors(['No se ha cambiado nada. Se revocaría el acceso al portal de']);
        expect($this->f['contact']->fresh()->disabled_at)->toBeNull();

        $body = planTool($this->f['user'], ClientsRevokeContact::class, ['client' => 'clinica', 'contact' => 'portal@clinica.test', 'confirm' => true]);

        expect($body['revoked'])->toBeTrue()
            ->and($this->f['contact']->fresh()->disabled_at)->not->toBeNull();

        AimsServer::actingAs($this->f['user'])->tool(ClientsRevokeContact::class, ['client' => 'clinica', 'contact' => 'portal@clinica.test', 'confirm' => true])
            ->assertHasErrors(['no tiene ningún contacto con acceso al portal']);
    });

    it('asks which contact when several match', function () {
        foreach (['a', 'b'] as $x) {
            User::factory()->create(['email' => "{$x}@clinica.test", 'name' => "Recepción {$x}"])->forceFill(['client_id' => $this->f['client']->id])->save();
        }

        AimsServer::actingAs($this->f['user'])->tool(ClientsRevokeContact::class, ['client' => 'clinica', 'contact' => 'recepcion', 'confirm' => true])
            ->assertHasErrors(['Varios contactos coinciden con «recepcion»']);
        expect(User::query()->whereNotNull('disabled_at')->count())->toBe(0);
    });

    it('only reaches contacts of that client, in its own workspace, for admins', function () {
        AimsServer::actingAs($this->f['user'])->tool(ClientsRevokeContact::class, ['client' => 'Ana', 'contact' => 'portal@clinica.test', 'confirm' => true])
            ->assertHasErrors(['«Ana Pérez» no tiene ningún contacto con acceso al portal']);

        AimsServer::actingAs(addMember($this->f, 'member'))->tool(ClientsRevokeContact::class, ['client' => 'clinica', 'contact' => 'portal@clinica.test', 'confirm' => true])
            ->assertHasErrors(['Solo los administradores del espacio pueden hacer esto']);

        $other = makeWorkspaceFixture();
        $foreignClient = Client::query()->create(['workspace_id' => $other['workspace']->id, 'type' => 'empresa', 'company_name' => 'Ajena', 'email' => 'a@a.test']);
        $foreignContact = User::factory()->create(['email' => 'c@ajena.test']);
        $foreignContact->forceFill(['client_id' => $foreignClient->id])->save();
        AimsServer::actingAs($this->f['user'])->tool(ClientsRevokeContact::class, ['client' => 'Ajena', 'contact' => 'c@ajena.test', 'confirm' => true])
            ->assertHasErrors(['Ningún cliente coincide con «Ajena»']);

        expect($foreignContact->fresh()->disabled_at)->toBeNull()
            ->and($this->f['contact']->fresh()->disabled_at)->toBeNull();
    });
});

it('clients-invite asks which client when ambiguous and sends nothing', function () {
    Client::query()->create(['workspace_id' => $this->f['workspace']->id, 'type' => 'persona', 'first_name' => 'Ana', 'last_name' => 'López', 'email' => 'al@x.test']);

    AimsServer::actingAs($this->f['user'])->tool(ClientsInvite::class, ['client' => 'Ana', 'email' => 'n@n.test', 'confirm' => true])
        ->assertHasErrors(['Varios clientes coinciden con «Ana»']);

    expect(ClientInvitation::query()->count())->toBe(0);
    Notification::assertNothingSent();
});
