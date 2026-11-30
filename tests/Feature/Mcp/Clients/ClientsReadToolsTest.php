<?php

declare(strict_types=1);

use App\Mcp\Servers\AimsServer;
use App\Modules\Clients\Mcp\Tools\ClientsList;
use App\Modules\Clients\Mcp\Tools\OffersGet;
use App\Modules\Clients\Mcp\Tools\OffersList;
use App\Modules\Clients\Mcp\Tools\PlanGet;
use App\Modules\Clients\Models\Client;
use App\Modules\Clients\Models\Offer;

if (! function_exists('mcpToolJson')) {
    function mcpToolJson(object $response): array
    {
        $method = new ReflectionMethod($response, 'content');
        $method->setAccessible(true);

        return json_decode(implode('', $method->invoke($response)), true) ?: [];
    }
}

/** A second workspace with its own client and a sent offer numbered 2026-077. */
function foreignOffer(): Offer
{
    $other = makeWorkspaceFixture(['team' => ['key' => 'OTR']]);
    $client = Client::query()->create([
        'workspace_id' => $other['workspace']->id, 'type' => 'empresa',
        'company_name' => 'Clínica Ajena SA', 'email' => 'x@ajena.test',
    ]);
    $offer = Offer::query()->create([
        'workspace_id' => $other['workspace']->id, 'client_id' => $client->id,
        'number' => '2026-077', 'title' => 'Fase secreta', 'status' => 'sent', 'sent_at' => now(),
    ]);
    $offer->packages()->create(['title' => 'Paquete ajeno', 'price_cents' => 99900, 'position' => 1]);

    return $offer;
}

function callTool(array $f, string $tool, array $args = []): array
{
    return mcpToolJson(AimsServer::actingAs($f['user'])->tool($tool, $args)->assertOk());
}

beforeEach(function () {
    $this->f = makeOfferFixture();
});

it('clients-list names every client of the workspace and nobody else', function () {
    foreignOffer();

    $body = callTool($this->f, ClientsList::class);

    expect(collect($body['clients'])->pluck('name')->sort()->values()->all())->toBe(['Ana Pérez', 'Clínica Ejemplo SL'])
        ->and($body['summary'])->toContain('2 clientes')
        ->and($body['summary'])->not->toContain('Ajena');

    $clinic = collect($body['clients'])->firstWhere('name', 'Clínica Ejemplo SL');
    expect($clinic['projects'])->toBe(['Web de reservas'])
        ->and($clinic['offers'])->toBe(1);
});

it('clients-list narrows by a name fragment without accents', function () {
    $body = callTool($this->f, ClientsList::class, ['query' => 'clinica']);

    expect($body['clients'])->toHaveCount(1)
        ->and($body['clients'][0]['name'])->toBe('Clínica Ejemplo SL');
});

it('offers-list gives totals and package counts', function () {
    sendOffer($this->f['offer']);
    $this->f['pkgA']->update(['status' => 'accepted', 'decided_at' => now()]);
    foreignOffer();

    $body = callTool($this->f, OffersList::class);

    expect($body['offers'])->toHaveCount(1);
    $o = $body['offers'][0];
    expect($o['number'])->toBe('2026-001')
        ->and($o['client'])->toBe('Clínica Ejemplo SL')
        ->and($o['status'])->toBe('sent')
        ->and($o['subtotal_cents'])->toBe(170000)
        ->and($o['total_cents'])->toBe(205700)
        ->and($o['accepted_cents'])->toBe(50000)
        ->and($o['counts'])->toBe(['pending' => 1, 'accepted' => 1, 'rejected' => 0])
        ->and($body['summary'])->toContain('2026-001')
        ->and($body['summary'])->toContain('1.700 €')
        ->and($body['summary'])->toContain('1 pendiente');
});

it('offers-list filters by client name', function () {
    $body = callTool($this->f, OffersList::class, ['client' => 'ana']);

    expect($body['offers'])->toBe([])
        ->and($body['summary'])->toContain('No hay presupuestos');
});

it('offers-get finds an offer by number or by title words', function () {
    foreach (['2026-001', 'fase 1'] as $ref) {
        $body = callTool($this->f, OffersGet::class, ['offer' => $ref]);

        expect($body['offer']['number'])->toBe('2026-001')
            ->and($body['offer']['totals'])->toBe(['subtotal_cents' => 170000, 'vat_cents' => 35700, 'total_cents' => 205700, 'accepted_cents' => 0]);
    }

    $packages = collect($body['offer']['packages']);
    expect($packages->pluck('title')->all())->toBe(['Exportaciones', 'Citas online'])
        ->and($packages[1]['depends_on'])->toBe(['Exportaciones'])
        ->and($packages[0]['tasks'])->toBe(['total' => 1, 'completed' => 0])
        ->and($body['summary'])->toContain('Exportaciones')
        ->and($body['summary'])->toContain('500 €');
});

it('offers-get never reaches another workspace', function () {
    foreignOffer();

    AimsServer::actingAs($this->f['user'])->tool(OffersGet::class, ['offer' => '2026-077'])
        ->assertHasErrors(['Ningún presupuesto coincide con «2026-077»']);
});

it('plan-get orders accepted packages and says why one is blocked', function () {
    sendOffer($this->f['offer']);
    $this->f['pkgA']->update(['status' => 'accepted', 'decided_at' => now()]);
    $this->f['pkgB']->update(['status' => 'accepted', 'decided_at' => now()]);

    $body = callTool($this->f, PlanGet::class);

    expect(collect($body['packages'])->pluck('title')->all())->toBe(['Exportaciones', 'Citas online'])
        ->and($body['packages'][0]['status'])->toBe('ready')
        ->and($body['packages'][1]['status'])->toBe('blocked')
        ->and($body['packages'][1]['blocked_reason'])->toBe('depende de «Exportaciones», que aún no está terminado')
        ->and($body['summary'])->toContain('1. Exportaciones')
        ->and($body['summary'])->toContain('2. Citas online');
});

it('plan-get filters by client and speaks an empty plan', function () {
    sendOffer($this->f['offer']);
    $this->f['pkgA']->update(['status' => 'accepted', 'decided_at' => now()]);

    expect(callTool($this->f, PlanGet::class, ['client' => 'clinica'])['packages'])->toHaveCount(1);

    $body = callTool($this->f, PlanGet::class, ['client' => 'ana perez']);
    expect($body['packages'])->toBe([])
        ->and($body['summary'])->toContain('No hay paquetes aceptados');
});

it('says which clients match when a name is ambiguous', function () {
    Client::query()->create([
        'workspace_id' => $this->f['workspace']->id, 'type' => 'empresa',
        'company_name' => 'Clínica Norte', 'email' => 'n@norte.test',
    ]);

    AimsServer::actingAs($this->f['user'])->tool(OffersList::class, ['client' => 'clinica'])
        ->assertHasErrors(['Varios clientes coinciden con «clinica»', 'Clínica Ejemplo SL', 'Clínica Norte']);
});
