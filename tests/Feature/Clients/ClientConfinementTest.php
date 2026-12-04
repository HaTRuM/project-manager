<?php

declare(strict_types=1);

use App\Modules\Issues\Models\Comment;
use Illuminate\Support\Facades\Route;

/**
 * Route sweep: a client contact must not get a 2xx from any route outside
 * the portal and their own account settings. Each route is hit as HTML and
 * as JSON, with "1" for every parameter, so a newly added staff route is
 * covered automatically.
 */
it('confines client users to the portal on every route', function (bool $workspaceBound) {
    // /mcp's scope check builds Passport's resource server, which needs keys.
    usePassportTestKeys();
    $user = makeClientFixture()['contact'];
    if (! $workspaceBound) {
        app()->forgetInstance('current.workspace');
    }

    // Allowed for clients (own account / portal) or public for everyone.
    $allowed = [
        '#^portal(/|$)#',
        '#^settings/(profile|security|password|appearance)$#',
        '#^user/#',
        '#^email/#',
        '#^up$#',
        '#^$#',
        '#^\.well-known/#',
        '#^oauth/register$#',
        '#^storage/#',
        // Public, stateless widget endpoints (no session; checked by key + origin).
        '#^widget/#',
        // Checked per file in SupportFileController (404 for other clients).
        '#^support/files/#',
    ];

    $leaks = [];
    foreach (Route::getRoutes() as $route) {
        $uri = $route->uri();
        if (collect($allowed)->contains(fn ($re) => preg_match($re, $uri))) {
            continue;
        }
        $path = '/'.preg_replace('/\{[^}]+\}/', '1', $uri);

        foreach (array_diff($route->methods(), ['HEAD', 'OPTIONS']) as $method) {
            foreach ([[], ['Accept' => 'application/json']] as $headers) {
                $this->flushSession();
                $status = $this->actingAs($user)
                    ->withHeaders($headers)
                    ->call($method, $path)
                    ->getStatusCode();
                if ($status >= 200 && $status < 300) {
                    $leaks[] = "{$method} {$path} ".($headers ? 'json' : 'html')." -> {$status}";
                }
            }
        }
    }

    expect($leaks)->toBe([]);
})->with([
    'workspace bound (worst case)' => true,
    'real client session' => false,
]);

it('sends a client user to the portal instead of onboarding', function () {
    $this->actingAs(makeClientFixture()['contact'])
        ->get('/onboarding')
        ->assertRedirect('/portal');
});

it('refuses OAuth consent and personal tokens to a client user', function () {
    $user = makeClientFixture()['contact'];

    $this->actingAs($user)->get('/oauth/authorize?client_id=x&response_type=code')
        ->assertRedirect('/portal');
    $this->actingAs($user)->post('/settings/developer/tokens', ['name' => 't'])
        ->assertForbidden();
    $this->actingAs($user)->post('/workspaces', ['name' => 'Mío'])
        ->assertForbidden();
});

it('does not let a client contact delete their account (it would erase their comments)', function () {
    $f = makeClientFixture();
    Comment::query()->create(['issue_id' => $f['loose']->id, 'user_id' => $f['contact']->id, 'body' => 'hola', 'visibility' => 'client']);
    $f['contact']->forceFill(['password' => 'una-clave-larga-123'])->save();

    $this->actingAs($f['contact'])
        ->delete('/settings/profile', ['password' => 'una-clave-larga-123'])
        ->assertForbidden();

    expect($f['contact']->fresh())->not->toBeNull();
});
