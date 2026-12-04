<?php

declare(strict_types=1);

use App\Mcp\Servers\AimsServer;
use App\Models\User;
use App\Modules\Clients\Mcp\Tools\ClientsCreate;
use App\Modules\Clients\Mcp\Tools\ClientsList;
use App\Modules\Clients\Mcp\Tools\ClientsUpdate;
use App\Modules\Clients\Models\Client;
use App\Modules\Issues\Mcp\Tools\IssuesUpdate;
use App\Modules\Projects\Models\Project;
use App\Modules\Teams\Models\Team;

if (! function_exists('mcpToolJson')) {
    function mcpToolJson(object $response): array
    {
        $method = new ReflectionMethod($response, 'content');
        $method->setAccessible(true);

        return json_decode(implode('', $method->invoke($response)), true) ?: [];
    }
}

function writeTool(User $user, string $tool, array $args): array
{
    return mcpToolJson(AimsServer::actingAs($user)->tool($tool, $args)->assertOk()->assertHasNoErrors());
}

beforeEach(function () {
    $this->f = makeClientFixture();
    // A second team, so a client can work with several (ENG and JAN).
    $this->jan = Team::factory()->create(['workspace_id' => $this->f['workspace']->id, 'key' => 'JAN', 'name' => 'Janus']);
});

it('creates a lead without email, linked to a free project and two teams', function () {
    $body = writeTool($this->f['user'], ClientsCreate::class, [
        'name' => 'Hotel Mar Azul', 'type' => 'empresa', 'status' => 'lead',
        'contact_name' => 'Lucía Gómez', 'phone' => '+34 600 000 000',
        'projects' => ['interno'], 'teams' => ['eng', 'Janus'],
    ]);

    expect($body['client'])->toMatchArray([
        'name' => 'Hotel Mar Azul', 'type' => 'empresa', 'status' => 'lead',
        'email' => null, 'contact_name' => 'Lucía Gómez', 'phone' => '+34 600 000 000',
    ])
        ->and(array_column($body['client']['teams'], 'key'))->toBe(['ENG', 'JAN'])
        ->and(array_column($body['client']['projects'], 'name'))->toBe(['Interno'])
        ->and($body['summary'])->toBe('Lead «Hotel Mar Azul» creado — proyectos: Interno; equipos: ENG, JAN.');

    $client = Client::query()->withoutGlobalScopes()->findOrFail($body['client']['id']);
    expect($client->workspace_id)->toBe($this->f['workspace']->id)
        ->and($client->company_name)->toBe('Hotel Mar Azul')
        ->and($this->f['internalProject']->fresh()->client_id)->toBe($client->id);
});

it('splits a person name and defaults to cliente', function () {
    $body = writeTool($this->f['user'], ClientsCreate::class, [
        'name' => 'María José  Ruiz Sanz', 'email' => 'mj@ruiz.test', 'contact_name' => 'ignorado',
    ]);

    $client = Client::query()->withoutGlobalScopes()->findOrFail($body['client']['id']);
    expect($body['client']['status'])->toBe('cliente')
        ->and($client->first_name)->toBe('María')
        ->and($client->last_name)->toBe('José Ruiz Sanz')
        ->and($client->contact_name)->toBeNull();
});

it('refuses a cliente without email and a duplicate email', function () {
    AimsServer::actingAs($this->f['user'])->tool(ClientsCreate::class, ['name' => 'Sin Email'])
        ->assertHasErrors(['Falta el email']);
    AimsServer::actingAs($this->f['user'])->tool(ClientsCreate::class, ['name' => 'Otra', 'email' => 'ana@otra.test'])
        ->assertHasErrors(['Ya hay un cliente con ese email']);

    expect(Client::query()->withoutGlobalScopes()->count())->toBe(2);
});

it('never takes a project from another client and writes nothing', function () {
    AimsServer::actingAs($this->f['user'])->tool(ClientsCreate::class, [
        'name' => 'Intruso', 'status' => 'lead', 'projects' => ['web-de-reservas'],
    ])->assertHasErrors(['«Web de reservas» ya es de Clínica Ejemplo SL']);

    expect($this->f['project']->fresh()->client_id)->toBe($this->f['client']->id)
        ->and(Client::query()->withoutGlobalScopes()->where('company_name', 'Intruso')->orWhere('first_name', 'Intruso')->exists())->toBeFalse();
});

it('refuses unknown teams and projects of another workspace', function () {
    $other = makeWorkspaceFixture(['team' => ['key' => 'OTR']]);
    Project::query()->create([
        'workspace_id' => $other['workspace']->id, 'name' => 'Proyecto Ajeno', 'slug' => 'proyecto-ajeno',
        'state' => 'started', 'creator_user_id' => $other['user']->id,
    ]);

    AimsServer::actingAs($this->f['user'])->tool(ClientsCreate::class, ['name' => 'X', 'status' => 'lead', 'teams' => ['OTR']])
        ->assertHasErrors(['Ningún equipo coincide con «OTR»']);
    AimsServer::actingAs($this->f['user'])->tool(ClientsCreate::class, ['name' => 'X', 'status' => 'lead', 'projects' => ['proyecto-ajeno']])
        ->assertHasErrors(['Ningún proyecto coincide']);
});

it('does not let guests write clients', function () {
    $guest = addMember($this->f, 'guest');

    AimsServer::actingAs($guest)->tool(ClientsCreate::class, ['name' => 'X', 'status' => 'lead'])
        ->assertHasErrors(['Los invitados no pueden crear clientes']);
    AimsServer::actingAs($guest)->tool(ClientsUpdate::class, ['client' => 'Ana', 'status' => 'lead'])
        ->assertHasErrors(['Los invitados no pueden cambiar clientes']);
});

it('turns a lead into a cliente once it has an email, and links teams', function () {
    $lead = writeTool($this->f['user'], ClientsCreate::class, ['name' => 'Bodega Sol', 'type' => 'empresa', 'status' => 'lead']);

    AimsServer::actingAs($this->f['user'])->tool(ClientsUpdate::class, ['client' => 'Bodega', 'status' => 'cliente'])
        ->assertHasErrors(['Un cliente necesita email']);

    $body = writeTool($this->f['user'], ClientsUpdate::class, [
        'client' => (string) $lead['client']['id'], 'status' => 'cliente', 'email' => 'hola@bodegasol.test',
        'add_teams' => ['ENG', 'JAN'],
    ]);

    expect($body['client'])->toMatchArray(['status' => 'cliente', 'email' => 'hola@bodegasol.test'])
        ->and(array_column($body['client']['teams'], 'key'))->toBe(['ENG', 'JAN']);

    $body = writeTool($this->f['user'], ClientsUpdate::class, ['client' => 'Bodega Sol', 'remove_teams' => ['eng']]);
    expect(array_column($body['client']['teams'], 'key'))->toBe(['JAN']);
});

it('only changes the fields it is given', function () {
    writeTool($this->f['user'], ClientsUpdate::class, ['client' => 'Clínica Ejemplo', 'phone' => '981 000 000', 'contact_name' => 'Dra. Mateo']);

    $c = $this->f['client']->fresh();
    expect($c->phone)->toBe('981 000 000')
        ->and($c->contact_name)->toBe('Dra. Mateo')
        ->and($c->company_name)->toBe('Clínica Ejemplo SL')
        ->and($c->email)->toBe('contacto@clinica.test')
        ->and($c->status)->toBe('cliente');
});

it('archives and brings a client back', function () {
    $body = writeTool($this->f['user'], ClientsUpdate::class, ['client' => 'Ana Pérez', 'status' => 'archivado']);
    expect($body['client']['status'])->toBe('archivado')
        ->and($this->f['otherClient']->fresh()->archived_at)->not->toBeNull();

    $list = writeTool($this->f['user'], ClientsList::class, []);
    expect(collect($list['clients'])->pluck('name')->all())->not->toContain('Ana Pérez');

    $body = writeTool($this->f['user'], ClientsUpdate::class, ['client' => 'Ana Pérez', 'status' => 'lead']);
    expect($body['client']['status'])->toBe('lead')
        ->and($this->f['otherClient']->fresh()->archived_at)->toBeNull();
});

it('moves a project between clients only through an explicit unlink', function () {
    AimsServer::actingAs($this->f['user'])->tool(ClientsUpdate::class, ['client' => 'Ana', 'add_projects' => ['Web de reservas']])
        ->assertHasErrors(['ya es de Clínica Ejemplo SL']);
    AimsServer::actingAs($this->f['user'])->tool(ClientsUpdate::class, ['client' => 'Ana', 'remove_projects' => ['Web de reservas']])
        ->assertHasErrors(['No están vinculados a Ana Pérez']);

    writeTool($this->f['user'], ClientsUpdate::class, ['client' => 'Clínica', 'remove_projects' => ['web-de-reservas']]);
    $body = writeTool($this->f['user'], ClientsUpdate::class, ['client' => 'Ana', 'add_projects' => ['Web de reservas']]);

    expect(array_column($body['client']['projects'], 'name'))->toBe(['App de Ana', 'Web de reservas'])
        ->and($this->f['project']->fresh()->client_id)->toBe($this->f['otherClient']->id);
});

it('asks which client when the reference is ambiguous', function () {
    Client::query()->create(['workspace_id' => $this->f['workspace']->id, 'type' => 'persona', 'first_name' => 'Ana', 'last_name' => 'López', 'email' => 'al@x.test']);

    AimsServer::actingAs($this->f['user'])->tool(ClientsUpdate::class, ['client' => 'Ana', 'phone' => '1'])
        ->assertHasErrors(['Varios clientes coinciden con «Ana»']);
});

it('clients-list shows status, contact and teams', function () {
    writeTool($this->f['user'], ClientsUpdate::class, ['client' => 'Clínica', 'add_teams' => ['JAN'], 'contact_name' => 'Dra. Mateo']);

    $row = collect(writeTool($this->f['user'], ClientsList::class, [])['clients'])->firstWhere('name', 'Clínica Ejemplo SL');
    expect($row)->toMatchArray(['status' => 'cliente', 'contact_name' => 'Dra. Mateo', 'teams' => ['JAN']]);
});

it('lets an agent write the client summary of an issue, and staff edit it on the web', function () {
    $issue = $this->f['child'];

    AimsServer::actingAs($this->f['user'])->tool(IssuesUpdate::class, [
        'identifier' => $issue->identifier(), 'client_summary' => 'Formulario listo para probar.', 'skip_plan' => true,
    ])->assertOk()->assertHasNoErrors();
    expect($issue->fresh()->client_summary)->toBe('Formulario listo para probar.');

    $this->actingAs($this->f['user'])
        ->patch('/issues/'.$issue->identifier(), ['client_summary' => 'Cambiado desde la web.'])
        ->assertRedirect();
    expect($issue->fresh()->client_summary)->toBe('Cambiado desde la web.');
});
