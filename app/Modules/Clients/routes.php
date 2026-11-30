<?php

declare(strict_types=1);

use App\Modules\Clients\Http\Controllers\ClientContactController;
use App\Modules\Clients\Http\Controllers\ClientController;
use App\Modules\Clients\Http\Controllers\ClientInvitationController;
use App\Modules\Clients\Http\Controllers\ClientProjectController;
use App\Modules\Clients\Http\Controllers\Portal\PortalHomeController;
use App\Modules\Clients\Http\Controllers\Portal\PortalInvitationController;
use App\Modules\Clients\Http\Controllers\Portal\PortalProjectController;
use App\Modules\Clients\Http\Controllers\Portal\PortalTaskController;
use App\Modules\Clients\Http\Middleware\EnsurePortalClient;
use Illuminate\Support\Facades\Route;

// Staff: manage clients of the current workspace.
Route::middleware(['web', 'auth', 'verified'])->group(function (): void {
    Route::get('clients', [ClientController::class, 'index'])->name('clients.index');
    Route::post('clients', [ClientController::class, 'store'])->name('clients.store');
    Route::get('clients/{client}', [ClientController::class, 'show'])->whereNumber('client')->name('clients.show');
    Route::patch('clients/{client}', [ClientController::class, 'update'])->whereNumber('client')->name('clients.update');
    Route::post('clients/{client}/archive', [ClientController::class, 'archive'])->whereNumber('client')->name('clients.archive');

    Route::put('clients/{client}/projects/{project}', [ClientProjectController::class, 'attach'])
        ->whereNumber(['client', 'project'])->name('clients.projects.attach');
    Route::delete('clients/{client}/projects/{project}', [ClientProjectController::class, 'detach'])
        ->whereNumber(['client', 'project'])->name('clients.projects.detach');

    Route::post('clients/{client}/invitations', [ClientInvitationController::class, 'store'])
        ->whereNumber('client')->middleware('throttle:20,1')->name('clients.invitations.store');
    Route::delete('clients/{client}/contacts/{user}', [ClientContactController::class, 'destroy'])
        ->whereNumber(['client', 'user'])->name('clients.contacts.destroy');
});

// Public: a client contact accepts their invitation.
Route::middleware(['web', 'guest', 'throttle:20,1'])->group(function (): void {
    Route::get('portal/invitacion/{token}', [PortalInvitationController::class, 'show'])->name('portal.invitation.show');
    Route::post('portal/invitacion/{token}', [PortalInvitationController::class, 'accept'])->name('portal.invitation.accept');
});

// Portal: read-only backlog + comments for client contacts.
Route::middleware(['web', 'auth', EnsurePortalClient::class])->prefix('portal')->group(function (): void {
    Route::get('/', PortalHomeController::class)->name('portal.home');
    Route::get('proyectos/{slug}', PortalProjectController::class)->name('portal.project');
    Route::get('tareas/{identifier}', [PortalTaskController::class, 'show'])->name('portal.task');
    Route::post('tareas/{identifier}/comentarios', [PortalTaskController::class, 'comment'])
        ->middleware('throttle:30,1')->name('portal.task.comment');
});
