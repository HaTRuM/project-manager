<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Hash;

it('sets a new password that works and signs the user out everywhere', function () {
    config(['session.driver' => 'database']);
    $user = User::factory()->create(['email' => 'ana@example.com']);
    DB::table('sessions')->insert([
        'id' => 'other-device-session-id-000000000000000', 'user_id' => $user->id,
        'ip_address' => '127.0.0.1', 'user_agent' => 'x', 'payload' => '', 'last_activity' => time(),
    ]);

    $this->artisan('user:password', ['email' => 'ana@example.com'])
        ->expectsQuestion('Nueva contraseña', 'correct-horse-battery')
        ->expectsQuestion('Confirma la contraseña', 'correct-horse-battery')
        ->expectsConfirmation("¿Cambiar la contraseña de {$user->name} y cerrar todas sus sesiones y tokens?", 'yes')
        ->assertSuccessful();

    expect(Hash::check('correct-horse-battery', $user->fresh()->password))->toBeTrue()
        ->and(DB::table('sessions')->where('user_id', $user->id)->exists())->toBeFalse();
});

it('changes nothing when not confirmed', function () {
    $user = User::factory()->create(['email' => 'ana@example.com']);
    $before = $user->password;

    $this->artisan('user:password', ['email' => 'ana@example.com'])
        ->expectsQuestion('Nueva contraseña', 'correct-horse-battery')
        ->expectsQuestion('Confirma la contraseña', 'correct-horse-battery')
        ->expectsConfirmation("¿Cambiar la contraseña de {$user->name} y cerrar todas sus sesiones y tokens?", 'no')
        ->assertFailed();

    expect($user->fresh()->password)->toBe($before);
});

it('fails for an unknown email', function () {
    $this->artisan('user:password', ['email' => 'nadie@example.com'])->assertFailed();
});

it('has no self-service password reset and no landing page', function () {
    expect(Route::has('password.request'))->toBeFalse()
        ->and(Route::has('password.email'))->toBeFalse();

    $this->get('/')->assertRedirect(route('login'));
    $this->get('/login')->assertOk()->assertDontSee('olvidado');
});
