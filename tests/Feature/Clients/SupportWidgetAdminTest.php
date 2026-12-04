<?php

declare(strict_types=1);

use App\Modules\Clients\Models\SupportTicket;
use App\Modules\Clients\Models\SupportWidget;
use App\Modules\Clients\Notifications\SupportTicketReplyNotification;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;

describe('configuring the widget', function () {
    beforeEach(function () {
        $this->f = makeClientFixture();
        $this->f['project']->teams()->syncWithoutDetaching([$this->f['team']->id]);
        $this->actingAs($this->f['user'])->withSession(['current_workspace_id' => $this->f['workspace']->id]);
    });

    it('enables the widget for a project and shows the secret once', function () {
        $this->post('/projects/web-de-reservas/support', [
            'team_id' => $this->f['team']->id,
            'allowed_origins' => "https://app.clinica.test\nhttps://staging.clinica.test",
        ])->assertRedirect();

        $w = SupportWidget::query()->sole();
        expect($w->allowed_origins)->toBe(['https://app.clinica.test', 'https://staging.clinica.test'])
            ->and($w->enabled)->toBeTrue()
            ->and(strlen($w->public_key))->toBeGreaterThan(20);

        $this->get('/projects/web-de-reservas/support')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('projects/Support')
                ->where('widget.public_key', $w->public_key)
                ->where('widget.secret', $w->secret)
            );
        $this->get('/projects/web-de-reservas/support')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('widget.secret', null));
    });

    it('rejects origins that are not plain https origins and teams outside the project', function () {
        $this->post('/projects/web-de-reservas/support', ['team_id' => $this->f['team']->id, 'allowed_origins' => 'https://app.test/path'])
            ->assertSessionHasErrors('allowed_origins');

        $other = makeWorkspaceFixture(['team' => ['key' => 'OTH']]);
        app()->instance('current.workspace', $this->f['workspace']);
        $this->post('/projects/web-de-reservas/support', ['team_id' => $other['team']->id, 'allowed_origins' => 'https://a.test'])
            ->assertSessionHasErrors('team_id');
    });

    it('rotates the secret', function () {
        $this->post('/projects/web-de-reservas/support', ['team_id' => $this->f['team']->id, 'allowed_origins' => 'https://a.test']);
        $old = SupportWidget::query()->sole()->secret;
        $this->get('/projects/web-de-reservas/support');

        $this->post('/projects/web-de-reservas/support/rotate')->assertRedirect();

        expect(SupportWidget::query()->sole()->secret)->not->toBe($old);
    });

    it('is not available to guests', function () {
        $guest = addMember($this->f, 'guest');
        $this->actingAs($guest)->post('/projects/web-de-reservas/support', ['team_id' => $this->f['team']->id, 'allowed_origins' => 'https://a.test'])
            ->assertForbidden();
    });

    it('never reveals the secret to a guest, nor burns the one-time reveal', function () {
        $this->post('/projects/web-de-reservas/support', ['team_id' => $this->f['team']->id, 'allowed_origins' => 'https://a.test']);
        $guest = addMember($this->f, 'guest');

        $this->actingAs($guest)->get('/projects/web-de-reservas/support')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('can_manage', false)
                ->where('widget.secret', null));

        expect(SupportWidget::query()->sole()->secret_revealed)->toBeFalse();
    });
});

describe('keeping the reporter informed', function () {
    beforeEach(function () {
        Notification::fake();
        $this->f = makeWidgetFixture();
        $this->issue = makeIssue($this->f['team'], $this->f['workspace'], $this->f['states']['Triage'], ['project_id' => $this->f['project']->id, 'title' => 'No carga']);
        $this->ticket = SupportTicket::query()->create([
            'issue_id' => $this->issue->id, 'support_widget_id' => $this->f['widget']->id, 'kind' => 'incidencia',
            'reporter_email' => 'dra@clinica.test', 'reporter_name' => 'Dra', 'verified' => true,
        ]);
        $this->actingAs($this->f['user'])->withSession(['current_workspace_id' => $this->f['workspace']->id]);
    });

    it('mails a verified reporter when the team answers visibly', function () {
        $this->post('/issues/'.$this->issue->identifier().'/comments', ['body' => 'Arreglado en 2.3.2', 'visibility' => 'client']);

        Notification::assertSentOnDemand(SupportTicketReplyNotification::class,
            fn ($n, $channels, $notifiable) => $notifiable->routes['mail'] === 'dra@clinica.test');
    });

    it('does not mail internal comments', function () {
        $this->post('/issues/'.$this->issue->identifier().'/comments', ['body' => 'interno']);

        Notification::assertNothingSent();
    });

    it('never mails an unverified reporter', function () {
        $this->ticket->update(['verified' => false]);
        $this->post('/issues/'.$this->issue->identifier().'/comments', ['body' => 'hola', 'visibility' => 'client']);

        Notification::assertNothingSent();
    });

    it('mails a verified reporter when the ticket is resolved', function () {
        $this->patch('/issues/'.$this->issue->identifier(), ['workflow_state_id' => $this->f['states']['Done']->id]);

        Notification::assertSentOnDemand(SupportTicketReplyNotification::class);
    });
});

it('shows the ticket details and screenshots on the issue page', function () {
    $f = makeWidgetFixture();
    $issue = makeIssue($f['team'], $f['workspace'], $f['states']['Triage'], ['project_id' => $f['project']->id]);
    $ticket = SupportTicket::query()->create([
        'issue_id' => $issue->id, 'support_widget_id' => $f['widget']->id, 'kind' => 'duda',
        'reporter_email' => 'x@y.test', 'reporter_name' => 'X', 'verified' => false,
        'page_url' => 'https://app.clinica.test/agenda', 'app_version' => '2.3.1',
    ]);
    $file = $ticket->files()->create(['disk' => 'local', 'path' => 'support/1/a.png', 'original_name' => 'a.png', 'mime' => 'image/png', 'size' => 10]);

    $this->actingAs($f['user'])->withSession(['current_workspace_id' => $f['workspace']->id])
        ->get('/issues/'.$issue->identifier())
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('support_ticket.kind', 'duda')
            ->where('support_ticket.reporter_email', 'x@y.test')
            ->where('support_ticket.verified', false)
            ->where('support_ticket.app_version', '2.3.1')
            ->where('support_ticket.files.0.url', url('/support/files/'.$file->id))
        );
});
