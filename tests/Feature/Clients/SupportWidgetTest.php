<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Clients\Models\SupportTicket;
use App\Modules\Clients\Notifications\SupportTicketReplyNotification;
use App\Modules\Issues\Models\Issue;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    Notification::fake();
    app()->forgetInstance('current.workspace');
    $this->f = makeWidgetFixture();
    $this->url = '/widget/v1/'.$this->f['widget']->public_key.'/tickets';
    $this->origin = ['Origin' => 'https://app.clinica.test'];
    $this->ticket = [
        'kind' => 'incidencia',
        'title' => 'No carga la agenda',
        'description' => 'Al abrir la agenda se queda en blanco.',
        'name' => 'Lucía Martín',
        'email' => 'lucia@pacientes.test',
        'page_url' => 'https://app.clinica.test/agenda',
        'user_agent' => 'Mozilla/5.0',
        'app_version' => '2.3.1',
        'viewport' => '1280x800',
    ];
});

describe('submitting a ticket', function () {
    it('lands as a triage task with the Soporte label and its metadata', function () {
        $this->withHeaders($this->origin)->post($this->url, $this->ticket)
            ->assertCreated()
            ->assertHeader('Access-Control-Allow-Origin', 'https://app.clinica.test')
            ->assertJsonStructure(['identifier']);

        $issue = Issue::query()->withoutGlobalScopes()->where('title', 'No carga la agenda')->sole();
        expect($issue->project_id)->toBe($this->f['project']->id)
            ->and($issue->team_id)->toBe($this->f['team']->id)
            ->and($issue->workflowState->type)->toBe('triage')
            ->and($issue->labels()->pluck('name')->all())->toContain('Soporte');

        $t = SupportTicket::query()->where('issue_id', $issue->id)->sole();
        expect($t->kind)->toBe('incidencia')
            ->and($t->reporter_email)->toBe('lucia@pacientes.test')
            ->and($t->verified)->toBeFalse()
            ->and($t->page_url)->toBe('https://app.clinica.test/agenda')
            ->and($t->app_version)->toBe('2.3.1');
    });

    it('sets no cookies on the third-party site', function () {
        $r = $this->withHeaders($this->origin)->post($this->url, $this->ticket);

        expect($r->headers->getCookies())->toBe([]);
    });

    it('answers the CORS preflight only for allowed origins', function () {
        $this->withHeaders($this->origin + ['Access-Control-Request-Method' => 'POST'])
            ->options($this->url)
            ->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', 'https://app.clinica.test')
            ->assertHeader('Vary', 'Origin');

        $r = $this->withHeaders(['Origin' => 'https://evil.test'])->options($this->url);
        expect($r->headers->has('Access-Control-Allow-Origin'))->toBeFalse();
    });

    it('rejects a request from another origin', function () {
        $this->withHeaders(['Origin' => 'https://evil.test'])->post($this->url, $this->ticket)->assertForbidden();
        expect(SupportTicket::query()->count())->toBe(0);
    });

    it('404s for an unknown or disabled widget', function () {
        $this->withHeaders($this->origin)->post('/widget/v1/wk_nope/tickets', $this->ticket)->assertNotFound();

        $this->f['widget']->update(['enabled' => false]);
        $this->withHeaders($this->origin)->post($this->url, $this->ticket)->assertNotFound();
    });

    it('silently drops submissions that fill the honeypot', function () {
        $this->withHeaders($this->origin)->post($this->url, $this->ticket + ['website' => 'http://spam.test'])
            ->assertCreated();

        expect(SupportTicket::query()->count())->toBe(0);
    });

    it('rate limits per widget and address', function () {
        foreach (range(1, 10) as $i) {
            $this->withHeaders($this->origin)->post($this->url, ['title' => "t{$i}"] + $this->ticket);
        }

        $this->withHeaders($this->origin)->post($this->url, $this->ticket)->assertStatus(429);
    });

    it('validates the kind and requires a contact when the identity is not signed', function () {
        $this->withHeaders($this->origin)->postJson($this->url, ['kind' => 'queja'] + $this->ticket)->assertJsonValidationErrors('kind');
        $this->withHeaders($this->origin)->postJson($this->url, array_diff_key($this->ticket, ['email' => 1]))->assertJsonValidationErrors('email');
    });
});

describe('signed identity', function () {
    it('marks the reporter as verified with a valid signature', function () {
        $token = widgetIdentityToken('secreto-de-firma-del-cliente', [
            'email' => 'dra.perez@clinica.test', 'name' => 'Dra. Pérez', 'external_id' => 'u-42', 'exp' => now()->addMinutes(10)->timestamp,
        ]);

        $this->withHeaders($this->origin)
            ->post($this->url, array_diff_key($this->ticket, ['email' => 1, 'name' => 1]) + ['identity' => $token])
            ->assertCreated();

        $t = SupportTicket::query()->sole();
        expect($t->verified)->toBeTrue()
            ->and($t->reporter_email)->toBe('dra.perez@clinica.test')
            ->and($t->reporter_external_id)->toBe('u-42');
    });

    it('rejects a tampered or expired token instead of downgrading it', function () {
        $good = widgetIdentityToken('secreto-de-firma-del-cliente', ['email' => 'a@b.test', 'exp' => now()->addMinutes(10)->timestamp]);
        $tampered = widgetIdentityToken('otro-secreto', ['email' => 'a@b.test', 'exp' => now()->addMinutes(10)->timestamp]);
        $expired = widgetIdentityToken('secreto-de-firma-del-cliente', ['email' => 'a@b.test', 'exp' => now()->subMinute()->timestamp]);

        foreach ([$tampered, $expired] as $token) {
            $this->withHeaders($this->origin)->postJson($this->url, ['identity' => $token] + $this->ticket)
                ->assertJsonValidationErrors('identity');
        }
        expect(SupportTicket::query()->count())->toBe(0);
        expect($good)->toBeString();
    });
});

describe('screenshots', function () {
    it('stores up to three images on the private disk', function () {
        $this->withHeaders($this->origin)->post($this->url, $this->ticket + [
            'screenshots' => [UploadedFile::fake()->image('a.png', 400, 300), UploadedFile::fake()->image('b.jpg')],
        ])->assertCreated();

        $files = SupportTicket::query()->sole()->files;
        expect($files)->toHaveCount(2)
            ->and($files->first()->disk)->toBe('local');
        Storage::disk('local')->assertExists($files->first()->path);
    });

    it('rejects SVG, oversized files and more than three', function () {
        $svg = UploadedFile::fake()->createWithContent('x.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $this->withHeaders($this->origin)->postJson($this->url, $this->ticket + ['screenshots' => [$svg]])
            ->assertJsonValidationErrors('screenshots.0');

        $big = UploadedFile::fake()->image('big.png')->size(6000);
        $this->withHeaders($this->origin)->postJson($this->url, $this->ticket + ['screenshots' => [$big]])
            ->assertJsonValidationErrors('screenshots.0');

        $four = array_map(fn ($i) => UploadedFile::fake()->image("s{$i}.png"), range(1, 4));
        $this->withHeaders($this->origin)->postJson($this->url, $this->ticket + ['screenshots' => $four])
            ->assertJsonValidationErrors('screenshots');
    });

    it('refuses a small file that declares a huge canvas (decompression bomb)', function () {
        $ihdr = 'IHDR'.pack('NNCCCCC', 30000, 30000, 8, 2, 0, 0, 0);
        $png = "\x89PNG\r\n\x1a\n".pack('N', 13).$ihdr.pack('N', crc32($ihdr))
            .pack('N', 0).'IEND'.pack('N', crc32('IEND'));
        $bomb = UploadedFile::fake()->createWithContent('bomb.png', $png);

        $this->withHeaders($this->origin)->postJson($this->url, $this->ticket + ['screenshots' => [$bomb]])
            ->assertStatus(422)
            ->assertJsonValidationErrors('screenshots');

        expect(SupportTicket::query()->count())->toBe(0);
    });

    it('serves a screenshot only to the workspace team and the project\'s client', function () {
        $this->withHeaders($this->origin)->post($this->url, $this->ticket + ['screenshots' => [UploadedFile::fake()->image('a.png')]]);
        $file = SupportTicket::query()->sole()->files->first();
        $path = '/support/files/'.$file->id;
        $this->flushHeaders();

        $this->actingAs($this->f['user'])->withSession(['current_workspace_id' => $this->f['workspace']->id])
            ->get($path)->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Security-Policy', 'sandbox');

        // Each user with a fresh session, as in real life.
        $this->flushSession();
        $this->actingAs($this->f['contact'])->get($path)->assertOk();

        $other = makeWorkspaceFixture();
        $this->flushSession();
        $this->actingAs($other['user'])->withSession(['current_workspace_id' => $other['workspace']->id])
            ->get($path)->assertNotFound();

        $ana = User::factory()->create();
        $ana->forceFill(['client_id' => $this->f['otherClient']->id])->save();
        $this->flushSession();
        $this->actingAs($ana)->get($path)->assertNotFound();
    });
});

it('does not mail the reporter on submission (no open relay)', function () {
    $this->withHeaders($this->origin)->post($this->url, $this->ticket);

    Notification::assertNothingSentTo(new AnonymousNotifiable);
    Notification::assertSentOnDemandTimes(SupportTicketReplyNotification::class, 0);
});

it('serves the embed script', function () {
    $this->get('/widget/v1.js')->assertOk()->assertHeader('Content-Type', 'application/javascript; charset=UTF-8');
});
