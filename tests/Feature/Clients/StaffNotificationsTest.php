<?php

declare(strict_types=1);

use App\Modules\Clients\Notifications\ClientCommentedNotification;
use App\Modules\Clients\Notifications\PackageDecidedNotification;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
});

describe('client comments', function () {
    it('tells the assignee and the project lead, not the client', function () {
        $f = makeClientFixture();
        $assignee = addMember($f, 'member');
        $lead = addMember($f, 'member');
        $f['loose']->update(['assignee_user_id' => $assignee->id]);
        $f['project']->update(['lead_user_id' => $lead->id]);
        app()->forgetInstance('current.workspace');

        $this->actingAs($f['contact'])
            ->post('/portal/tareas/'.$f['loose']->identifier().'/comentarios', ['body' => '¿Para cuándo?']);

        Notification::assertSentTo([$assignee, $lead], ClientCommentedNotification::class);
        Notification::assertNotSentTo($f['contact'], ClientCommentedNotification::class);
    });

    it('falls back to the workspace owner when nobody is responsible', function () {
        $f = makeClientFixture();
        app()->forgetInstance('current.workspace');

        $this->actingAs($f['contact'])
            ->post('/portal/tareas/'.$f['loose']->identifier().'/comentarios', ['body' => 'Hola']);

        Notification::assertSentTo($f['user'], ClientCommentedNotification::class);
    });

    it('does not fire for staff comments', function () {
        $f = makeClientFixture();
        $this->actingAs($f['user'])->withSession(['current_workspace_id' => $f['workspace']->id])
            ->post('/issues/'.$f['loose']->identifier().'/comments', ['body' => 'interno']);

        Notification::assertNothingSentTo($f['user']);
    });
});

describe('package decisions', function () {
    it('tells whoever created the offer when the client decides', function () {
        $f = makeOfferFixture();
        sendOffer($f['offer']);
        app()->forgetInstance('current.workspace');

        $this->actingAs($f['contact'])
            ->post('/portal/ofertas/'.$f['offer']->number.'/paquetes/'.$f['pkgA']->id.'/aceptar');

        Notification::assertSentTo($f['user'], PackageDecidedNotification::class,
            fn (PackageDecidedNotification $n) => $n->accepted === true && $n->packageTitle === 'Exportaciones');
    });
});

it('rejects a disabled contact at login', function () {
    $f = makeClientFixture();
    $f['contact']->forceFill(['disabled_at' => now(), 'password' => 'una-clave-larga-123'])->save();

    $this->post('/login', ['email' => $f['contact']->email, 'password' => 'una-clave-larga-123'])
        ->assertSessionHasErrors('email');

    $this->assertGuest();
});
