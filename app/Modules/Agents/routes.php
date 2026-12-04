<?php

declare(strict_types=1);

use App\Modules\Agents\Http\Controllers\AgentController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth', 'verified'])->group(function (): void {
    Route::get('agents', [AgentController::class, 'index'])->name('agents.index');

    // Creating an agent or showing a secret needs a recent password
    // confirmation; the page sends the browser here first when it is stale.
    Route::redirect('agents/confirm-password', '/agents')
        ->middleware('password.confirm')
        ->name('agents.confirm-password');

    Route::middleware(['password.confirm', 'throttle:20,1'])->group(function (): void {
        Route::post('agents', [AgentController::class, 'store'])->name('agents.store');
        Route::post('agents/{agent}/token', [AgentController::class, 'token'])->name('agents.token');
        Route::put('agents/{agent}/webhook', [AgentController::class, 'webhook'])->name('agents.webhook');
    });

    Route::patch('agents/{agent}', [AgentController::class, 'update'])->name('agents.update');
    Route::post('agents/{agent}/revoke', [AgentController::class, 'revoke'])->name('agents.revoke');
    Route::delete('agents/{agent}', [AgentController::class, 'destroy'])->name('agents.destroy');
    Route::put('agents-instructions', [AgentController::class, 'instructions'])->name('agents.instructions');
});
