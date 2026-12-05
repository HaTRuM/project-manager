<?php

declare(strict_types=1);

use App\Core\Theme\Theme;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

beforeEach(fn () => Cache::flush());

it('loads a preset', function () {
    $c = Theme::resolve('tinta', null);

    expect($c['light']['accent'])->toBe('#1D2B64')
        ->and($c['dark']['paper'])->toBe('#14161C');
});

it('falls back to terracota for an unknown preset', function () {
    expect(Theme::resolve('neon', null)['light']['accent'])->toBe(Theme::PRESETS['terracota']['light']['accent']);
});

it('lets a file override any colour and derives a missing dark one', function () {
    $file = tempnam(sys_get_temp_dir(), 'theme');
    file_put_contents($file, json_encode(['light' => ['accent' => '#0a7cff', 'paper' => '#ffffff']]));

    $c = Theme::resolve('terracota', $file);

    expect($c['light']['accent'])->toBe('#0A7CFF')
        ->and($c['light']['paper'])->toBe('#FFFFFF')
        // No dark accent given: a lighter version of the light one, not the preset's terracota.
        ->and($c['dark']['accent'])->not->toBe(Theme::PRESETS['terracota']['dark']['accent'])
        ->and(Theme::luminance($c['dark']['accent']))->toBeGreaterThan(Theme::luminance('#0A7CFF'))
        // Paper keeps the preset's dark one.
        ->and($c['dark']['paper'])->toBe(Theme::PRESETS['terracota']['dark']['paper']);
    unlink($file);
});

it('ignores invalid colours and unreadable files', function () {
    $file = tempnam(sys_get_temp_dir(), 'theme');
    file_put_contents($file, json_encode(['light' => ['accent' => 'red;}</style><script>', 'text' => '#12345']]));

    $c = Theme::resolve('tinta', $file);
    expect($c['light']['accent'])->toBe('#1D2B64')->and($c['light']['text'])->toBe('#1C2333');
    expect(Theme::resolve('tinta', '/nope/theme.json')['light']['accent'])->toBe('#1D2B64');
    unlink($file);
});

it('picks readable text on each fill', function () {
    expect(Theme::readableOn('#1D2B64', ['paper' => '#F4F5F2', 'text' => '#1C2333']))->toBe('#FFFFFF')
        ->and(Theme::readableOn('#F5C04E', ['paper' => '#17181A', 'text' => '#EDEDED']))->toBe('#17181A');
});

it('puts the colours on the page', function () {
    config(['theme.preset' => 'bosque']);
    $user = User::factory()->create();

    $html = $this->actingAs($user)->get('/settings/appearance')->getContent();

    expect($html)->toContain('--t-accent-light:#2F6B3A')
        ->toContain('--t-accent-dark:#7BC48A')
        ->toContain('--t-accent-fg-light:#FFFFFF');
});
