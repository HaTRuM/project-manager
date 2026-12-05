<?php

declare(strict_types=1);

use App\Modules\Changes\Http\Controllers\ChangesController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth', 'verified'])->group(function (): void {
    Route::get('changes', [ChangesController::class, 'index'])->name('changes.index');
});
