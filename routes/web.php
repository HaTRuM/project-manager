<?php

use App\Http\Controllers\Auth\GithubOAuthController;
use App\Http\Controllers\PlanRawController;
use App\Http\Controllers\ResourceFileController;
use App\Modules\Issues\Http\Controllers\InboxController;
use Illuminate\Support\Facades\Route;

// Self-hosted: no landing page. Signed in → the work; otherwise → login.
Route::get('/', fn () => auth()->check()
    ? redirect()->route('issues.index')
    : redirect()->route('login'))->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::redirect('dashboard', '/issues')->name('dashboard');
    Route::get('inbox', [InboxController::class, 'index'])->name('inbox.index');
    Route::post('inbox/read', [InboxController::class, 'markAllRead'])->name('inbox.read');
    Route::get('/plans/{plan}/raw', PlanRawController::class)->name('plans.raw');
    Route::get('files/{kind}/{resource}', ResourceFileController::class)
        ->whereIn('kind', ['issue', 'project', 'cycle'])
        ->whereNumber('resource')
        ->name('resource-files.show');
});

// GitHub OAuth — sign in and account linking.
Route::get('gh/redirect', [GithubOAuthController::class, 'redirect'])->name('oauth.github.redirect');
Route::get('gh/callback', [GithubOAuthController::class, 'callback'])->name('oauth.github.callback');
Route::middleware(['auth'])->delete('gh/disconnect', [GithubOAuthController::class, 'disconnect'])
    ->name('oauth.github.disconnect');

require __DIR__.'/settings.php';
