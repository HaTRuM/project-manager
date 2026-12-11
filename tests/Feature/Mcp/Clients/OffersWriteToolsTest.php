<?php

declare(strict_types=1);

use App\Mcp\Servers\AimsServer;
use App\Models\User;
use App\Modules\Clients\Mcp\Tools\OffersCreate;
use App\Modules\Clients\Mcp\Tools\OffersPackagesAdd;
use App\Modules\Clients\Mcp\Tools\OffersPackagesAddSprint;
use App\Modules\Clients\Mcp\Tools\OffersPackagesRemove;
use App\Modules\Clients\Mcp\Tools\OffersPackagesUpdate;
use App\Modules\Clients\Mcp\Tools\OffersSend;
use App\Modules\Clients\Mcp\Tools\OffersUpdate;
use App\Modules\Clients\Models\Client;
use App\Modules\Clients\Models\Offer;
use App\Modules\Clients\Models\OfferPackage;
use App\Modules\Clients\Notifications\OfferSentNotification;
use App\Modules\Cycles\Models\Cycle;
use App\Modules\Projects\Models\Project;
use Illuminate\Support\Facades\Notification;

if (! function_exists('mcpToolJson')) {
    function mcpToolJson(object $response): array
    {
        $method = new ReflectionMethod($response, 'content');
        $method->setAccessible(true);

        return json_decode(implode('', $method->invoke($response)), true) ?: [];
    }
}

function offerTool(User $user, string $tool, array $args): array
{
    return mcpToolJson(AimsServer::actingAs($user)->tool($tool, $args)->assertOk()->assertHasNoErrors());
}

/** A second workspace with its own client, offer (also numbered 2026-001) and sprint. */
function foreignOfferFixture(): array
{
    $other = makeWorkspaceFixture(['team' => ['key' => 'OTR']]);
    $client = Client::query()->create([
        'workspace_id' => $other['workspace']->id, 'type' => 'empresa', 'company_name' => 'Ajena SA', 'email' => 'a@ajena.test',
    ]);
    $offer = Offer::query()->create([
        'workspace_id' => $other['workspace']->id, 'client_id' => $client->id, 'number' => '2026-001',
        'title' => 'Oferta ajena', 'vat_rate' => 21, 'created_by_user_id' => $other['user']->id,
    ]);
    $offer->packages()->create(['title' => 'Paquete ajeno', 'price_cents' => 100, 'position' => 1]);
    $cycle = Cycle::query()->create(['team_id' => $other['team']->id, 'name' => 'Sprint ajeno', 'number' => 7, 'starts_at' => now()->subDay(), 'ends_at' => now()->addWeek()]);

    return $other + compact('client', 'offer', 'cycle');
}

beforeEach(function () {
    $this->f = makeOfferFixture();
    Notification::fake();
});

describe('offers-create', function () {
    it('creates a numbered draft for a client and one of its projects', function () {
        $body = offerTool($this->f['user'], OffersCreate::class, [
            'client' => 'clinica', 'title' => 'Fase 2', 'project' => 'web de reservas', 'vat_rate' => 10, 'valid_until' => '2027-01-31',
        ]);

        expect($body['offer'])->toMatchArray([
            'number' => '2026-002', 'title' => 'Fase 2', 'client' => 'Clínica Ejemplo SL', 'project' => 'Web de reservas',
            'status' => 'draft', 'vat_rate' => 10, 'valid_until' => '2027-01-31', 'packages' => [],
        ])->and($body['summary'])->toContain('Presupuesto 2026-002 «Fase 2» creado en borrador para Clínica Ejemplo SL');

        $offer = Offer::query()->withoutGlobalScopes()->findOrFail($body['offer']['id']);
        expect($offer->workspace_id)->toBe($this->f['workspace']->id)
            ->and($offer->created_by_user_id)->toBe($this->f['user']->id);
    });

    it('defaults VAT to 21 and refuses a project of another client', function () {
        AimsServer::actingAs($this->f['user'])->tool(OffersCreate::class, ['client' => 'clinica', 'title' => 'X', 'project' => 'App de Ana'])
            ->assertHasErrors(['Ningún proyecto de Clínica Ejemplo SL coincide con «App de Ana»']);
        expect(Offer::query()->withoutGlobalScopes()->count())->toBe(1);

        expect(offerTool($this->f['user'], OffersCreate::class, ['client' => 'ana', 'title' => 'Y'])['offer']['vat_rate'])->toBe(21);
    });

    it('asks which client when ambiguous and never reaches another workspace', function () {
        Client::query()->create(['workspace_id' => $this->f['workspace']->id, 'type' => 'persona', 'first_name' => 'Ana', 'last_name' => 'López', 'email' => 'al@x.test']);
        AimsServer::actingAs($this->f['user'])->tool(OffersCreate::class, ['client' => 'Ana', 'title' => 'X'])
            ->assertHasErrors(['Varios clientes coinciden con «Ana»']);

        foreignOfferFixture();
        AimsServer::actingAs($this->f['user'])->tool(OffersCreate::class, ['client' => 'Ajena', 'title' => 'X'])
            ->assertHasErrors(['Ningún cliente coincide con «Ajena»']);

        expect(Offer::query()->withoutGlobalScopes()->where('workspace_id', $this->f['workspace']->id)->count())->toBe(1);
    });

    it('refuses guests', function () {
        AimsServer::actingAs(addMember($this->f, 'guest'))->tool(OffersCreate::class, ['client' => 'clinica', 'title' => 'X'])
            ->assertHasErrors(['Los invitados no pueden hacer esto']);
    });
});

describe('offers-update', function () {
    it('changes only the fields given and can clear the deadline', function () {
        $this->f['offer']->update(['valid_until' => '2027-03-01', 'intro' => 'Hola']);

        $body = offerTool($this->f['user'], OffersUpdate::class, ['offer' => '2026-001', 'vat_rate' => 4, 'valid_until' => '']);

        expect($body['offer'])->toMatchArray(['title' => 'Fase 1', 'intro' => 'Hola', 'vat_rate' => 4, 'valid_until' => null])
            ->and($body['offer']['totals']['vat_cents'])->toBe(6800);
    });

    it('refuses a sent offer, guests and another workspace\'s offer', function () {
        AimsServer::actingAs(addMember($this->f, 'guest'))->tool(OffersUpdate::class, ['offer' => '2026-001', 'title' => 'X'])
            ->assertHasErrors(['Los invitados no pueden hacer esto']);

        $foreign = foreignOfferFixture();
        AimsServer::actingAs($this->f['user'])->tool(OffersUpdate::class, ['offer' => 'ajena', 'title' => 'X'])
            ->assertHasErrors(['Ningún presupuesto coincide con «ajena»']);
        expect($foreign['offer']->fresh()->title)->toBe('Oferta ajena');

        sendOffer($this->f['offer']);
        AimsServer::actingAs($this->f['user'])->tool(OffersUpdate::class, ['offer' => '2026-001', 'title' => 'X'])
            ->assertHasErrors(['ya se ha enviado y no se puede modificar']);
        expect($this->f['offer']->fresh()->title)->toBe('Fase 1');
    });

    it('validates like the web', function () {
        AimsServer::actingAs($this->f['user'])->tool(OffersUpdate::class, ['offer' => 'Fase 1', 'vat_rate' => 150])
            ->assertHasErrors(['IVA']);
    });
});

describe('offers-packages', function () {
    it('adds a package with tasks and a dependency, priced in Spanish euros', function () {
        $this->f['child']->update(['parent_issue_id' => null]);
        $body = offerTool($this->f['user'], OffersPackagesAdd::class, [
            'offer' => '2026-001', 'title' => 'Reservas', 'price' => '1.250,50', 'lead_time_days' => 15,
            'issues' => ['ENG-1'], 'depends_on' => ['Citas online'],
        ]);

        $pkg = $body['offer']['packages'][2];
        expect($pkg)->toMatchArray([
            'position' => 3, 'title' => 'Reservas', 'price_cents' => 125050, 'lead_time_days' => 15,
            'issues' => ['ENG-1'], 'depends_on' => ['Citas online'],
        ])->and($body['summary'])->toBe('Paquete 3 «Reservas» (1.250,50 €, 15 días, 1 tarea, depende de Citas online) añadido al presupuesto 2026-001.');
    });

    it('writes nothing when a task is foreign, taken or ambiguous', function () {
        AimsServer::actingAs($this->f['user'])->tool(OffersPackagesAdd::class, ['offer' => '2026-001', 'title' => 'X', 'price' => '10', 'issues' => ['Cosa de Ana']])
            ->assertHasErrors(['Ninguna tarea de los proyectos de Clínica Ejemplo SL coincide con «Cosa de Ana»']);
        AimsServer::actingAs($this->f['user'])->tool(OffersPackagesAdd::class, ['offer' => '2026-001', 'title' => 'X', 'price' => '10', 'issues' => ['ENG-3']])
            ->assertHasErrors(['Alguna tarea ya está en otro paquete: Exportaciones']);
        makeIssue($this->f['team'], $this->f['workspace'], $this->f['states']['Todo'], ['title' => 'Exportar CSV', 'project_id' => $this->f['project']->id]);
        AimsServer::actingAs($this->f['user'])->tool(OffersPackagesAdd::class, ['offer' => '2026-001', 'title' => 'X', 'price' => '10', 'issues' => ['exportar']])
            ->assertHasErrors(['Varias tareas coinciden con «exportar»']);
        AimsServer::actingAs($this->f['user'])->tool(OffersPackagesAdd::class, ['offer' => '2026-001', 'title' => 'X', 'price' => 'mucho'])
            ->assertHasErrors(['Escribe el precio en euros']);

        expect($this->f['offer']->packages()->count())->toBe(2);
    });

    it('updates fields and tasks of a package found by position', function () {
        $body = offerTool($this->f['user'], OffersPackagesUpdate::class, [
            'offer' => 'Fase 1', 'package' => '2', 'price' => '1300', 'add_issues' => ['Reservas online'], 'remove_issues' => ['ENG-2'],
        ]);

        expect($body['offer']['packages'][1])->toMatchArray([
            'title' => 'Citas online', 'price_cents' => 130000, 'lead_time_days' => 20, 'issues' => ['ENG-1'], 'depends_on' => ['Exportaciones'],
        ]);
    });

    it('replaces dependencies and refuses a cycle without writing', function () {
        AimsServer::actingAs($this->f['user'])->tool(OffersPackagesUpdate::class, ['offer' => '2026-001', 'package' => 'Exportaciones', 'depends_on' => ['Citas online']])
            ->assertHasErrors(['Esa dependencia crearía un ciclo entre paquetes']);
        AimsServer::actingAs($this->f['user'])->tool(OffersPackagesUpdate::class, ['offer' => '2026-001', 'package' => 'Exportaciones', 'title' => 'Nuevo', 'depends_on' => ['Citas online']])
            ->assertHasErrors(['ciclo']);
        expect($this->f['pkgA']->fresh()->title)->toBe('Exportaciones');

        $body = offerTool($this->f['user'], OffersPackagesUpdate::class, ['offer' => '2026-001', 'package' => 'Citas', 'depends_on' => []]);
        expect($body['offer']['packages'][1]['depends_on'])->toBe([]);
    });

    it('asks which package when the title is ambiguous', function () {
        $this->f['offer']->packages()->create(['title' => 'Citas presenciales', 'price_cents' => 100, 'position' => 3]);

        AimsServer::actingAs($this->f['user'])->tool(OffersPackagesUpdate::class, ['offer' => '2026-001', 'package' => 'citas', 'price' => '1'])
            ->assertHasErrors(['Varios paquetes de 2026-001 coinciden con «citas»: 2. Citas online, 3. Citas presenciales']);
        AimsServer::actingAs($this->f['user'])->tool(OffersPackagesUpdate::class, ['offer' => '2026-001', 'package' => '9', 'price' => '1'])
            ->assertHasErrors(['no tiene un paquete 9']);
    });

    it('previews a removal and deletes only with confirm', function () {
        AimsServer::actingAs($this->f['user'])->tool(OffersPackagesRemove::class, ['offer' => '2026-001', 'package' => 'Exportaciones'])
            ->assertHasErrors(['No se ha borrado nada. Se borraría el paquete 1 «Exportaciones» (500 €, 10 días, 1 tarea) del presupuesto 2026-001. Dejarían de depender de él: «Citas online».']);
        expect($this->f['pkgA']->fresh())->not->toBeNull();

        $body = offerTool($this->f['user'], OffersPackagesRemove::class, ['offer' => '2026-001', 'package' => '1', 'confirm' => true]);
        expect($this->f['pkgA']->fresh())->toBeNull()
            ->and($body['offer']['packages'])->toHaveCount(1)
            ->and($body['offer']['packages'][0]['depends_on'])->toBe([]);
    });

    it('fills a package with the client\'s tasks of the current sprint', function () {
        $this->f['child']->update(['parent_issue_id' => null]);
        $cycle = Cycle::query()->create(['team_id' => $this->f['team']->id, 'name' => 'Sprint 3', 'number' => 3, 'starts_at' => now()->subDay(), 'ends_at' => now()->addWeek()]);
        foreach (['epic', 'child', 'foreign', 'internal'] as $k) {
            $this->f[$k]->update(['cycle_id' => $cycle->id]);
        }

        $body = offerTool($this->f['user'], OffersPackagesAddSprint::class, ['offer' => '2026-001', 'package' => 'Exportaciones']);

        // ENG-2 is in «Citas online»; Ana's and the internal task are not this client's.
        expect($body['added'])->toBe(1)
            ->and($body['offer']['packages'][0]['issues'])->toBe(['ENG-1', 'ENG-3'])
            ->and($body['summary'])->toStartWith('1 tarea de Sprint 3 en el paquete «Exportaciones»');
    });

    it('never reaches another workspace\'s sprint, nor lets guests edit packages', function () {
        foreignOfferFixture();
        AimsServer::actingAs($this->f['user'])->tool(OffersPackagesAddSprint::class, ['offer' => '2026-001', 'package' => '1', 'team_key' => 'OTR', 'number' => 7])
            ->assertHasErrors(['Ningún equipo con la clave «OTR»']);

        $guest = addMember($this->f, 'guest');
        foreach ([
            [OffersPackagesAdd::class, ['offer' => '2026-001', 'title' => 'X', 'price' => '1']],
            [OffersPackagesUpdate::class, ['offer' => '2026-001', 'package' => '1', 'price' => '1']],
            [OffersPackagesRemove::class, ['offer' => '2026-001', 'package' => '1', 'confirm' => true]],
            [OffersPackagesAddSprint::class, ['offer' => '2026-001', 'package' => '1']],
        ] as [$tool, $args]) {
            AimsServer::actingAs($guest)->tool($tool, $args)->assertHasErrors(['Los invitados no pueden hacer esto']);
        }
        expect($this->f['offer']->packages()->count())->toBe(2);
    });

    it('depends on a package of another offer of the same client, named with its number', function () {
        $phase2 = Offer::query()->create([
            'workspace_id' => $this->f['workspace']->id, 'client_id' => $this->f['client']->id, 'number' => '2026-002',
            'title' => 'Fase 2', 'vat_rate' => 21, 'created_by_user_id' => $this->f['user']->id,
        ]);
        $phase2->packages()->create(['title' => 'Exportaciones', 'price_cents' => 100, 'position' => 1]);

        AimsServer::actingAs($this->f['user'])->tool(OffersPackagesUpdate::class, ['offer' => '2026-002', 'package' => '1', 'depends_on' => ['Exportaciones']])
            ->assertHasErrors(['Varios paquetes coinciden con «Exportaciones»']);

        offerTool($this->f['user'], OffersPackagesAdd::class, ['offer' => '2026-002', 'title' => 'Informes', 'price' => '100', 'depends_on' => ['2026-001 Exportaciones']]);
        $informes = OfferPackage::query()->where('title', 'Informes')->firstOrFail();
        expect($informes->dependencies()->pluck('offer_packages.id')->all())->toBe([$this->f['pkgA']->id]);
    });
});

describe('offers-send', function () {
    it('previews what will be sent and to whom, and sends nothing', function () {
        AimsServer::actingAs($this->f['user'])->tool(OffersSend::class, ['offer' => '2026-001'])
            ->assertHasErrors([
                'No se ha enviado nada. Se enviaría el presupuesto 2026-001 «Fase 1» a Clínica Ejemplo SL: 2 paquetes',
                'total 1.700 € más IVA (2.057 € con IVA)',
                'Llegaría un email a: portal@clinica.test.',
            ]);

        expect($this->f['offer']->fresh()->status)->toBe(Offer::DRAFT);
        Notification::assertNothingSent();
    });

    it('needs the exact number to send, then freezes and emails the contacts', function () {
        AimsServer::actingAs($this->f['user'])->tool(OffersSend::class, ['offer' => 'Fase 1', 'confirm' => true])
            ->assertHasErrors(['repite con offer: "2026-001" y confirm: true']);
        Notification::assertNothingSent();

        $body = offerTool($this->f['user'], OffersSend::class, ['offer' => '2026-001', 'confirm' => true]);

        expect($body['notified'])->toBe(['portal@clinica.test'])
            ->and($body['offer']['status'])->toBe('sent')
            ->and($this->f['pkgA']->fresh()->snapshot)->not->toBeNull();
        Notification::assertSentTo($this->f['contact'], OfferSentNotification::class);

        AimsServer::actingAs($this->f['user'])->tool(OffersSend::class, ['offer' => '2026-001', 'confirm' => true])
            ->assertHasErrors(['ya se ha enviado']);
    });

    it('says in the preview why it cannot be sent yet', function () {
        $this->f['pkgA']->issues()->detach();

        AimsServer::actingAs($this->f['user'])->tool(OffersSend::class, ['offer' => '2026-001', 'confirm' => true])
            ->assertHasErrors(['Aún no se puede enviar 2026-001: Estos paquetes no tienen tareas: Exportaciones.']);
        expect($this->f['offer']->fresh()->status)->toBe(Offer::DRAFT);
    });

    it('warns when nobody would get the email', function () {
        $this->f['contact']->forceFill(['disabled_at' => now()])->save();

        AimsServer::actingAs($this->f['user'])->tool(OffersSend::class, ['offer' => '2026-001'])
            ->assertHasErrors(['NO llegaría ningún email']);
    });

    it('refuses guests and another workspace\'s offer', function () {
        AimsServer::actingAs(addMember($this->f, 'guest'))->tool(OffersSend::class, ['offer' => '2026-001', 'confirm' => true])
            ->assertHasErrors(['Los invitados no pueden hacer esto']);

        $foreign = foreignOfferFixture();
        $foreign['offer']->packages()->first()->issues()->attach(makeIssue($foreign['team'], $foreign['workspace'], $foreign['states']['Todo'])->id);
        AimsServer::actingAs($this->f['user'])->tool(OffersSend::class, ['offer' => 'Oferta ajena', 'confirm' => true])
            ->assertHasErrors(['Ningún presupuesto coincide con «Oferta ajena»']);

        expect($foreign['offer']->fresh()->status)->toBe(Offer::DRAFT)
            ->and($this->f['offer']->fresh()->status)->toBe(Offer::DRAFT);
        Notification::assertNothingSent();
    });
});

it('keeps another workspace\'s projects out of offers-create', function () {
    $foreign = foreignOfferFixture();
    Project::query()->create([
        'workspace_id' => $foreign['workspace']->id, 'client_id' => $foreign['client']->id, 'name' => 'Proyecto Ajeno',
        'slug' => 'proyecto-ajeno', 'state' => 'started', 'creator_user_id' => $foreign['user']->id,
    ]);

    AimsServer::actingAs($this->f['user'])->tool(OffersCreate::class, ['client' => 'clinica', 'title' => 'X', 'project' => 'proyecto-ajeno'])
        ->assertHasErrors(['Ningún proyecto de Clínica Ejemplo SL coincide']);
});

dataset('offer write tools', [
    'offers-update' => [OffersUpdate::class, ['title' => 'X']],
    'offers-packages-add' => [OffersPackagesAdd::class, ['title' => 'X', 'price' => '1']],
    'offers-packages-update' => [OffersPackagesUpdate::class, ['package' => '1', 'price' => '1']],
    'offers-packages-remove' => [OffersPackagesRemove::class, ['package' => '1', 'confirm' => true]],
    'offers-packages-add-sprint' => [OffersPackagesAddSprint::class, ['package' => '1']],
    'offers-send' => [OffersSend::class, ['confirm' => true]],
]);

it('never reaches another workspace\'s offer', function (string $tool, array $args) {
    $foreign = foreignOfferFixture();

    AimsServer::actingAs($this->f['user'])->tool($tool, ['offer' => 'Oferta ajena'] + $args)
        ->assertHasErrors(['Ningún presupuesto coincide con «Oferta ajena»']);

    expect($foreign['offer']->fresh()->only(['title', 'status']))->toBe(['title' => 'Oferta ajena', 'status' => 'draft'])
        ->and($foreign['offer']->packages()->pluck('price_cents')->all())->toBe([100]);
    Notification::assertNothingSent();
})->with('offer write tools');

it('asks which offer when the reference is ambiguous and writes nothing', function (string $tool, array $args) {
    Offer::query()->create([
        'workspace_id' => $this->f['workspace']->id, 'client_id' => $this->f['client']->id, 'number' => '2026-002',
        'title' => 'Fase 1 bis', 'vat_rate' => 21, 'created_by_user_id' => $this->f['user']->id,
    ]);

    AimsServer::actingAs($this->f['user'])->tool($tool, ['offer' => 'Fase 1'] + $args)
        ->assertHasErrors(['Varios presupuestos coinciden con «Fase 1»']);

    expect($this->f['offer']->fresh()->only(['title', 'status']))->toBe(['title' => 'Fase 1', 'status' => 'draft'])
        ->and($this->f['offer']->packages()->pluck('price_cents')->all())->toBe([50000, 120000]);
    Notification::assertNothingSent();
})->with('offer write tools');

it('accepts positions sent as numbers', function () {
    $body = offerTool($this->f['user'], OffersPackagesAdd::class, ['offer' => '2026-001', 'title' => 'Z', 'price' => 99, 'depends_on' => [2]]);

    expect($body['offer']['packages'][2])->toMatchArray(['price_cents' => 9900, 'depends_on' => ['Citas online']]);
});
