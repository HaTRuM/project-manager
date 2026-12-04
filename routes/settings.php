<?php

use App\Http\Controllers\Settings\DeveloperController;
use App\Http\Controllers\Settings\PersonalTokenController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\SecurityController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->group(function () {
    Route::redirect('settings', '/settings/profile');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('settings/profile', [ProfileController::class, 'update'])->name('profile.update');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::delete('settings/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::get('settings/security', [SecurityController::class, 'edit'])->name('security.edit');

    Route::put('settings/password', [SecurityController::class, 'update'])
        ->middleware('throttle:6,1')
        ->name('user-password.update');

    Route::inertia('settings/appearance', 'settings/Appearance')->name('appearance.edit');

    Route::get('settings/developer', [DeveloperController::class, 'show'])
        ->name('settings.developer');
    Route::post('settings/developer/clients/dedupe', [DeveloperController::class, 'keepLatestPerClient'])
        ->name('settings.developer.dedupe');
    Route::post('settings/developer/clients/{clientId}/keep-latest', [DeveloperController::class, 'keepLatestForClient'])
        ->name('settings.developer.client.keep-latest');
    Route::delete('settings/developer/clients/{clientId}', [DeveloperController::class, 'revokeClient'])
        ->name('settings.developer.client.revoke');

    Route::get('settings/developer/tokens', [PersonalTokenController::class, 'index'])
        ->name('settings.developer.tokens.index');
    // Creating a personal token needs a recent password confirmation. The
    // token forms call the API with fetch(), which gets a bare 423; they
    // send the browser here, which confirms and comes back to the page.
    Route::redirect('settings/developer/confirm-password', '/settings/developer')
        ->middleware('password.confirm')
        ->name('settings.developer.confirm-password');
    Route::post('settings/developer/tokens', [PersonalTokenController::class, 'store'])
        ->middleware(['password.confirm', 'throttle:10,1'])
        ->name('settings.developer.tokens.store');
    Route::delete('settings/developer/tokens/{tokenId}', [PersonalTokenController::class, 'destroy'])
        ->name('settings.developer.tokens.destroy');
});
