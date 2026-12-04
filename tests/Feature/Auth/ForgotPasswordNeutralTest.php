<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
});

it('answers the same for an unknown email as for a known one', function () {
    $user = User::factory()->create();

    $known = $this->from(route('password.request'))->post(route('password.email'), ['email' => $user->email]);
    $unknown = $this->from(route('password.request'))->post(route('password.email'), ['email' => 'nadie@example.com']);
    // A second request for the known email hits the broker's own throttle.
    $again = $this->from(route('password.request'))->post(route('password.email'), ['email' => $user->email]);

    foreach ([$known, $unknown, $again] as $response) {
        $response->assertRedirect(route('password.request'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', __('passwords.sent'));
    }

    expect(__('passwords.sent'))->toStartWith('Si existe una cuenta');
});

it('answers the same over JSON', function () {
    $user = User::factory()->create();

    $known = $this->postJson(route('password.email'), ['email' => $user->email])->assertOk()->json();
    $unknown = $this->postJson(route('password.email'), ['email' => 'nadie@example.com'])->assertOk()->json();

    expect($unknown)->toBe($known);
});

it('throttles reset-link requests per IP', function () {
    foreach (range(1, 5) as $i) {
        $this->postJson(route('password.email'), ['email' => "nadie{$i}@example.com"])->assertOk();
    }

    $this->postJson(route('password.email'), ['email' => 'otro@example.com'])
        ->assertStatus(429)
        ->assertJsonValidationErrors('email');

    $this->from(route('password.request'))
        ->post(route('password.email'), ['email' => 'otro@example.com'])
        ->assertRedirect(route('password.request'))
        ->assertSessionHasErrors('email');
});
