<?php

declare(strict_types=1);

use App\Modules\Clients\Http\Middleware\DenyClientUsers;
use App\Modules\Review\Http\Controllers\DecideController;
use App\Modules\Review\Http\Controllers\EvidenceController;
use Illuminate\Support\Facades\Route;
use Laravel\Passport\Http\Middleware\CheckTokenForAnyScope;

// Agents upload mockups and videos with their MCP token.
Route::post('api/deliveries/{delivery}/media', [EvidenceController::class, 'upload'])
    ->middleware(['auth:api', CheckTokenForAnyScope::using('mcp', 'mcp:use'), DenyClientUsers::class, 'throttle:60,1'])
    ->name('review.upload');

Route::middleware(['web', 'auth'])->group(function (): void {
    // Members, and client contacts for deliveries shared with them.
    Route::get('review/media/{media}', [EvidenceController::class, 'show'])->name('review.media');
});

Route::middleware(['web', 'auth', 'verified'])->group(function (): void {
    Route::get('decide', [DecideController::class, 'index'])->name('decide.index');
    Route::post('deliveries/{delivery}/approve', [DecideController::class, 'approve'])->name('deliveries.approve');
    Route::post('deliveries/{delivery}/return', [DecideController::class, 'return'])->name('deliveries.return');
    Route::post('deliveries/{delivery}/share', [DecideController::class, 'share'])->name('deliveries.share');
    Route::post('deliveries/{delivery}/media', [DecideController::class, 'upload'])->name('deliveries.media');
    Route::post('issues/{identifier}/criteria', [DecideController::class, 'criteria'])->name('issues.criteria');
    Route::post('issues/{identifier}/variants', [DecideController::class, 'variants'])->name('issues.variants');
    Route::post('issues/{identifier}/decision', [DecideController::class, 'decide'])->name('issues.decision');
    Route::post('ideas/{identifier}/decide', [DecideController::class, 'idea'])->name('ideas.decide');
    Route::post('questions/{question}/answer', [DecideController::class, 'answer'])->name('questions.answer');
});
