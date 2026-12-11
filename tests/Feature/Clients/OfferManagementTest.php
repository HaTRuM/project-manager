<?php

declare(strict_types=1);

use App\Modules\Clients\Models\Client;
use App\Modules\Clients\Models\Offer;
use App\Modules\Clients\Models\OfferPackage;
use App\Modules\Clients\Notifications\OfferSentNotification;
use App\Modules\Cycles\Models\Cycle;
use Illuminate\Support\Facades\Notification;
use Inertia\Support\SessionKey;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    $this->f = makeOfferFixture();
    $this->actingAs($this->f['user'])->withSession(['current_workspace_id' => $this->f['workspace']->id]);
    $this->base = '/offers/'.$this->f['offer']->id;
});

describe('drafting offers', function () {
    it('creates a draft with the next number of the year', function () {
        $this->post('/offers', [
            'client_id' => $this->f['client']->id, 'title' => 'Fase 2', 'vat_rate' => 21,
        ])->assertRedirect();

        $offer = Offer::query()->where('title', 'Fase 2')->sole();
        expect($offer->number)->toBe(now()->year.'-002')
            ->and($offer->status)->toBe('draft');
    });

    it('refuses a client of another workspace', function () {
        $other = makeWorkspaceFixture();
        $foreign = Client::query()->create(['workspace_id' => $other['workspace']->id, 'type' => 'empresa', 'company_name' => 'X', 'email' => 'x@x.test']);
        app()->instance('current.workspace', $this->f['workspace']);

        $this->post('/offers', ['client_id' => $foreign->id, 'title' => 'Hack'])->assertSessionHasErrors('client_id');
    });

    it('shows the offer with packages, totals and dependencies', function () {
        $this->get($this->base)
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('offers/Show')
                ->has('offer.packages', 2)
                ->where('offer.packages.0.title', 'Exportaciones')
                ->where('offer.packages.1.depends_on.0', $this->f['pkgA']->id)
                ->where('offer.totals.subtotal_cents', 170000)
                ->where('offer.totals.vat_cents', 35700)
                ->where('offer.totals.total_cents', 205700)
            );
    });

    it('adds a package with a price in euros', function () {
        $this->post($this->base.'/packages', ['title' => 'Informes', 'price' => '350,50', 'lead_time_days' => 5])
            ->assertRedirect();

        expect(OfferPackage::query()->where('title', 'Informes')->value('price_cents'))->toBe(35050);
    });

    it('is not allowed for guests', function () {
        $guest = addMember($this->f, 'guest');

        $this->actingAs($guest)->post($this->base.'/packages', ['title' => 'X', 'price' => '1'])->assertForbidden();
    });
});

describe('tasks in packages', function () {
    it('only accepts tasks from the client\'s projects', function () {
        $this->put($this->base.'/packages/'.$this->f['pkgA']->id.'/issues', ['issue_ids' => [$this->f['internal']->id]])
            ->assertSessionHasErrors('issue_ids');
    });

    it('keeps a task in at most one live package', function () {
        $this->put($this->base.'/packages/'.$this->f['pkgA']->id.'/issues', ['issue_ids' => [$this->f['loose']->id, $this->f['child']->id]])
            ->assertSessionHasErrors('issue_ids');
    });

    it('lets a task be offered again once its package was rejected', function () {
        $this->f['pkgB']->update(['status' => 'rejected']);

        $this->put($this->base.'/packages/'.$this->f['pkgA']->id.'/issues', ['issue_ids' => [$this->f['loose']->id, $this->f['child']->id]])
            ->assertSessionHasNoErrors();

        expect($this->f['pkgA']->issues()->count())->toBe(2);
    });

    it('adds the client\'s tasks of a sprint in one go', function () {
        $cycle = Cycle::query()->create(['team_id' => $this->f['team']->id, 'name' => 'Sprint 3', 'number' => 3, 'starts_at' => now(), 'ends_at' => now()->addWeeks(2)]);
        $this->f['pkgB']->issues()->detach(); // its task is inside the épica
        $this->f['epic']->update(['cycle_id' => $cycle->id]);
        $this->f['internal']->update(['cycle_id' => $cycle->id]);
        $pkg = $this->f['offer']->packages()->create(['title' => 'Sprint 3', 'price_cents' => 300000]);

        $this->post($this->base.'/packages/'.$pkg->id.'/sprint', ['cycle_id' => $cycle->id])->assertRedirect();

        expect($pkg->issues()->pluck('issues.id')->all())->toBe([$this->f['epic']->id]);
    });
});

describe('package dependencies', function () {
    it('rejects a cycle', function () {
        $this->put($this->base.'/packages/'.$this->f['pkgA']->id.'/dependencies', ['package_ids' => [$this->f['pkgB']->id]])
            ->assertSessionHasErrors('package_ids');
    });

    it('rejects a self dependency', function () {
        $this->put($this->base.'/packages/'.$this->f['pkgA']->id.'/dependencies', ['package_ids' => [$this->f['pkgA']->id]])
            ->assertSessionHasErrors('package_ids');
    });

    it('can depend on a package of an earlier offer of the same client', function () {
        $earlier = Offer::query()->create(['workspace_id' => $this->f['workspace']->id, 'client_id' => $this->f['client']->id, 'number' => '2025-009', 'title' => 'Base']);
        $base = $earlier->packages()->create(['title' => 'Base', 'price_cents' => 1]);

        $this->put($this->base.'/packages/'.$this->f['pkgA']->id.'/dependencies', ['package_ids' => [$base->id]])
            ->assertSessionHasNoErrors();
    });

    it('cannot depend on another client\'s package', function () {
        $other = Offer::query()->create(['workspace_id' => $this->f['workspace']->id, 'client_id' => $this->f['otherClient']->id, 'number' => '2026-050', 'title' => 'Ana']);
        $foreign = $other->packages()->create(['title' => 'De Ana', 'price_cents' => 1]);

        $this->put($this->base.'/packages/'.$this->f['pkgA']->id.'/dependencies', ['package_ids' => [$foreign->id]])
            ->assertSessionHasErrors('package_ids');
    });
});

describe('sending', function () {
    it('sends the offer, freezes it and mails the client contacts', function () {
        Notification::fake();

        $this->post($this->base.'/send')->assertRedirect();

        $offer = $this->f['offer']->fresh();
        expect($offer->status)->toBe('sent')
            ->and($offer->sent_at)->not->toBeNull()
            ->and($this->f['pkgB']->fresh()->snapshot['issues'][0]['title'])->toBe('Formulario de cita')
            ->and($this->f['pkgB']->fresh()->snapshot['price_cents'])->toBe(120000);
        Notification::assertSentTo($this->f['contact'], OfferSentNotification::class);
    });

    it('refuses to send while a dependency lives in another offer that is still a draft', function () {
        $draft = Offer::query()->create(['workspace_id' => $this->f['workspace']->id, 'client_id' => $this->f['client']->id, 'number' => '2026-009', 'title' => 'Otra']);
        $other = $draft->packages()->create(['title' => 'Base en borrador', 'price_cents' => 1]);
        $this->f['pkgA']->dependencies()->attach($other->id);

        $this->post($this->base.'/send')->assertSessionHasErrors('offer');
        expect($this->f['offer']->fresh()->status)->toBe('draft');
    });

    it('sends when the cross-offer dependency was already sent', function () {
        Notification::fake();
        $earlier = Offer::query()->create(['workspace_id' => $this->f['workspace']->id, 'client_id' => $this->f['client']->id, 'number' => '2026-000', 'title' => 'Base', 'status' => 'sent', 'sent_at' => now()]);
        $base = $earlier->packages()->create(['title' => 'Base enviada', 'price_cents' => 1]);
        $this->f['pkgA']->dependencies()->attach($base->id);

        $this->post($this->base.'/send')->assertSessionHasNoErrors();
        expect($this->f['offer']->fresh()->status)->toBe('sent');
    });

    it('warns when the client has nobody with portal access', function () {
        Notification::fake();
        $this->f['contact']->forceFill(['disabled_at' => now()])->save();

        $this->post($this->base.'/send')
            ->assertSessionHas(SessionKey::FLASH_DATA, fn ($flash) => $flash['toast']['type'] === 'warning');

        Notification::assertNothingSent();
    });

    it('refuses to send an offer with an empty package', function () {
        $this->f['offer']->packages()->create(['title' => 'Vacío', 'price_cents' => 100]);

        $this->post($this->base.'/send')->assertSessionHasErrors('offer');
        expect($this->f['offer']->fresh()->status)->toBe('draft');
    });

    it('does not allow editing a sent offer', function () {
        sendOffer($this->f['offer']);

        $this->patch($this->base.'/packages/'.$this->f['pkgA']->id, ['title' => 'Más barato', 'price' => '1'])->assertStatus(409);
        $this->put($this->base.'/packages/'.$this->f['pkgA']->id.'/issues', ['issue_ids' => []])->assertStatus(409);
        $this->delete($this->base.'/packages/'.$this->f['pkgA']->id)->assertStatus(409);
        expect($this->f['pkgA']->fresh()->price_cents)->toBe(50000);
    });
});
