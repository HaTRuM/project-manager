<?php

declare(strict_types=1);

use Illuminate\Http\Middleware\TrustHosts;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

it('trusts only the client IP and scheme from a local proxy, never the host', function () {
    Route::get('/__probe', fn (Request $request) => [
        'host' => $request->getHost(),
        'secure' => $request->isSecure(),
        'ip' => $request->ip(),
        'url' => url('/x'),
    ]);

    $plainHost = $this->getJson('/__probe')->json('host');

    $res = $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
        ->withHeaders([
            'X-Forwarded-For' => '203.0.113.7',
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Host' => 'evil.example.com',
            'X-Forwarded-Port' => '8443',
            'X-Forwarded-Prefix' => '/evil',
        ])
        ->getJson('/__probe')
        ->assertOk()
        ->assertJsonPath('ip', '203.0.113.7')
        ->assertJsonPath('secure', true)
        ->assertJsonPath('host', $plainHost);

    expect($res->json('url'))->toStartWith("https://{$plainHost}")
        ->not->toContain('evil')
        ->not->toContain('8443');
});

it('trusts exactly the APP_URL host, no subdomains or look-alikes', function () {
    config(['app.url' => 'https://p.marcogandara.com']);

    $patterns = app(TrustHosts::class)->hosts();
    $trusted = fn (string $host): bool => collect($patterns)->contains(fn (string $p) => preg_match('{'.$p.'}i', $host) === 1);

    expect($trusted('p.marcogandara.com'))->toBeTrue()
        ->and($trusted('evil.com'))->toBeFalse()
        ->and($trusted('x.p.marcogandara.com'))->toBeFalse()
        ->and($trusted('p.marcogandara.com.evil.com'))->toBeFalse()
        ->and($trusted('pxmarcogandara.com'))->toBeFalse();
});
