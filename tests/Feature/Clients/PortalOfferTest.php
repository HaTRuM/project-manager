<?php

declare(strict_types=1);

use App\Modules\Clients\Models\Offer;
use Inertia\Support\SessionKey;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    $this->f = makeOfferFixture();
    sendOffer($this->f['offer']);
    app()->forgetInstance('current.workspace');
    $this->actingAs($this->f['contact']);
    $this->url = '/portal/ofertas/'.$this->f['offer']->number;
});

it('lists sent offers of the client only', function () {
    Offer::query()->create(['workspace_id' => $this->f['workspace']->id, 'client_id' => $this->f['client']->id, 'number' => '2026-002', 'title' => 'Borrador']);
    $ana = Offer::query()->create(['workspace_id' => $this->f['workspace']->id, 'client_id' => $this->f['otherClient']->id, 'number' => '2026-003', 'title' => 'De Ana', 'status' => 'sent', 'sent_at' => now()]);

    $this->get('/portal/ofertas')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('portal/Offers')
            ->has('offers', 1)
            ->where('offers.0.number', '2026-001')
            ->where('offers.0.pending', 2)
        );

    $this->get('/portal/ofertas/2026-002')->assertNotFound();
    $this->get('/portal/ofertas/'.$ana->number)->assertNotFound();
});

it('shows packages with price, plazo, tasks and what they require', function () {
    $this->get($this->url)
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('portal/Offer')
            ->where('offer.vat_rate', 21)
            ->has('offer.packages', 2)
            ->where('offer.packages.1.title', 'Citas online')
            ->where('offer.packages.1.price_cents', 120000)
            ->where('offer.packages.1.lead_time_days', 20)
            ->where('offer.packages.1.stories.0.title', 'Reservas online')
            ->where('offer.packages.1.stories.0.tasks.0.title', 'Formulario de cita')
            ->where('offer.packages.0.tasks.0.title', 'Exportar PDF')
            ->where('offer.packages.1.requires.0.title', 'Exportaciones')
            ->where('offer.packages.1.requires.0.status', 'pending')
        );
});

it('accepts and rejects packages', function () {
    $this->post($this->url.'/paquetes/'.$this->f['pkgA']->id.'/aceptar')->assertRedirect();
    $this->post($this->url.'/paquetes/'.$this->f['pkgB']->id.'/rechazar')->assertRedirect();

    expect($this->f['pkgA']->fresh()->status)->toBe('accepted')
        ->and($this->f['pkgA']->fresh()->decided_by_user_id)->toBe($this->f['contact']->id)
        ->and($this->f['pkgB']->fresh()->status)->toBe('rejected');
});

it('lets the client accept a package before its dependency, with a warning', function () {
    $this->post($this->url.'/paquetes/'.$this->f['pkgB']->id.'/aceptar')
        ->assertRedirect()
        ->assertSessionHas(SessionKey::FLASH_DATA, fn ($flash) => $flash['toast']['type'] === 'warning'
            && str_contains($flash['toast']['message'], 'Exportaciones'));

    expect($this->f['pkgB']->fresh()->status)->toBe('accepted');
});

it('does not let a decision be changed', function () {
    $this->post($this->url.'/paquetes/'.$this->f['pkgA']->id.'/aceptar');

    $this->post($this->url.'/paquetes/'.$this->f['pkgA']->id.'/rechazar')->assertStatus(409);
    expect($this->f['pkgA']->fresh()->status)->toBe('accepted');
});

it('does not accept decisions once the offer expired', function () {
    $this->f['offer']->update(['valid_until' => now()->subDay()]);

    $this->post($this->url.'/paquetes/'.$this->f['pkgA']->id.'/aceptar')->assertStatus(409);
});

it('does not let a client decide on another offer\'s package', function () {
    $ana = Offer::query()->create(['workspace_id' => $this->f['workspace']->id, 'client_id' => $this->f['otherClient']->id, 'number' => '2026-004', 'title' => 'De Ana', 'status' => 'sent', 'sent_at' => now()]);
    $pkg = $ana->packages()->create(['title' => 'X', 'price_cents' => 1]);

    $this->post($this->url.'/paquetes/'.$pkg->id.'/aceptar')->assertNotFound();
    $this->post('/portal/ofertas/2026-004/paquetes/'.$pkg->id.'/aceptar')->assertNotFound();
});
