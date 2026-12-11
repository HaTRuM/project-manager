<?php

declare(strict_types=1);

use App\Modules\Clients\Http\Controllers\ClientContactController;
use App\Modules\Clients\Http\Controllers\ClientController;
use App\Modules\Clients\Http\Controllers\ClientInvitationController;
use App\Modules\Clients\Http\Controllers\ClientPreviewController;
use App\Modules\Clients\Http\Controllers\ClientProjectController;
use App\Modules\Clients\Http\Controllers\DevelopmentPlanController;
use App\Modules\Clients\Http\Controllers\OfferController;
use App\Modules\Clients\Http\Controllers\OfferDeckController;
use App\Modules\Clients\Http\Controllers\OfferPackageController;
use App\Modules\Clients\Http\Controllers\Portal\PortalHomeController;
use App\Modules\Clients\Http\Controllers\Portal\PortalInvitationController;
use App\Modules\Clients\Http\Controllers\Portal\PortalOfferController;
use App\Modules\Clients\Http\Controllers\Portal\PortalProjectController;
use App\Modules\Clients\Http\Controllers\Portal\PortalTaskController;
use App\Modules\Clients\Http\Controllers\ProjectSupportController;
use App\Modules\Clients\Http\Controllers\SupportFileController;
use App\Modules\Clients\Http\Controllers\Widget\WidgetScriptController;
use App\Modules\Clients\Http\Controllers\Widget\WidgetTicketController;
use App\Modules\Clients\Http\Middleware\DenyClientUsers;
use App\Modules\Clients\Http\Middleware\EnsurePortalClient;
use Illuminate\Support\Facades\Route;
use Laravel\Passport\Http\Middleware\CheckTokenForAnyScope;

// Agents upload the images of an offer's presentation with their MCP token.
Route::post('api/offers/{offer}/images', [OfferDeckController::class, 'image'])
    ->whereNumber('offer')
    ->middleware(['auth:api', CheckTokenForAnyScope::using('mcp', 'mcp:use'), DenyClientUsers::class, 'throttle:60,1'])
    ->name('offers.images');

// Staff: manage clients of the current workspace.
Route::middleware(['web', 'auth', 'verified'])->group(function (): void {
    Route::get('clients', [ClientController::class, 'index'])->name('clients.index');
    Route::post('clients', [ClientController::class, 'store'])->name('clients.store');
    Route::get('clients/{client}', [ClientController::class, 'show'])->whereNumber('client')->name('clients.show');
    Route::patch('clients/{client}', [ClientController::class, 'update'])->whereNumber('client')->name('clients.update');
    Route::post('clients/{client}/archive', [ClientController::class, 'archive'])->whereNumber('client')->name('clients.archive');

    // Look at the portal as this client sees it (read-only, own session).
    Route::post('clients/{client}/preview', [ClientPreviewController::class, 'store'])->whereNumber('client')->name('clients.preview.start');
    Route::delete('clients/{client}/preview', [ClientPreviewController::class, 'destroy'])->whereNumber('client')->name('clients.preview.stop');

    Route::put('clients/{client}/projects/{project}', [ClientProjectController::class, 'attach'])
        ->whereNumber(['client', 'project'])->name('clients.projects.attach');
    Route::delete('clients/{client}/projects/{project}', [ClientProjectController::class, 'detach'])
        ->whereNumber(['client', 'project'])->name('clients.projects.detach');

    Route::post('clients/{client}/invitations', [ClientInvitationController::class, 'store'])
        ->whereNumber('client')->middleware('throttle:20,1')->name('clients.invitations.store');
    Route::delete('clients/{client}/contacts/{user}', [ClientContactController::class, 'destroy'])
        ->whereNumber(['client', 'user'])->name('clients.contacts.destroy');

    // Offers (presupuestos) made of packages, and the development plan.
    Route::get('offers', [OfferController::class, 'index'])->name('offers.index');
    Route::post('offers', [OfferController::class, 'store'])->name('offers.store');
    Route::get('offers/{offer}', [OfferController::class, 'show'])->whereNumber('offer')->name('offers.show');
    Route::patch('offers/{offer}', [OfferController::class, 'update'])->whereNumber('offer')->name('offers.update');
    Route::post('offers/{offer}/send', [OfferController::class, 'send'])->whereNumber('offer')->name('offers.send');
    Route::get('offers/{offer}/presentation/{deck}', [OfferDeckController::class, 'show'])->whereNumber(['offer', 'deck'])->name('offers.deck');
    Route::post('offers/{offer}/presentation/{deck}/share', [OfferDeckController::class, 'share'])->whereNumber(['offer', 'deck'])->name('offers.deck.share');
    Route::delete('offers/{offer}/presentation/share', [OfferDeckController::class, 'hide'])->whereNumber('offer')->name('offers.deck.hide');
    Route::post('offers/{offer}/packages', [OfferPackageController::class, 'store'])->whereNumber('offer')->name('offers.packages.store');
    Route::patch('offers/{offer}/packages/{package}', [OfferPackageController::class, 'update'])->whereNumber(['offer', 'package'])->name('offers.packages.update');
    Route::delete('offers/{offer}/packages/{package}', [OfferPackageController::class, 'destroy'])->whereNumber(['offer', 'package'])->name('offers.packages.destroy');
    Route::put('offers/{offer}/packages/{package}/issues', [OfferPackageController::class, 'issues'])->whereNumber(['offer', 'package'])->name('offers.packages.issues');
    Route::post('offers/{offer}/packages/{package}/sprint', [OfferPackageController::class, 'sprint'])->whereNumber(['offer', 'package'])->name('offers.packages.sprint');
    Route::put('offers/{offer}/packages/{package}/dependencies', [OfferPackageController::class, 'dependencies'])->whereNumber(['offer', 'package'])->name('offers.packages.dependencies');

    Route::get('projects/{slug}/support', [ProjectSupportController::class, 'show'])->name('projects.support');
    Route::post('projects/{slug}/support', [ProjectSupportController::class, 'store'])->name('projects.support.store');
    Route::post('projects/{slug}/support/rotate', [ProjectSupportController::class, 'rotate'])->name('projects.support.rotate');

    Route::get('plan', [DevelopmentPlanController::class, 'index'])->name('plan.index');
    Route::put('plan/order', [DevelopmentPlanController::class, 'reorder'])->name('plan.reorder');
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
    Route::post('tareas/{identifier}/entregas/{delivery}/veredicto', [PortalTaskController::class, 'verdict'])
        ->middleware('throttle:20,1')->name('portal.task.verdict');
    Route::get('ofertas', [PortalOfferController::class, 'index'])->name('portal.offers');
    Route::get('ofertas/{number}', [PortalOfferController::class, 'show'])->name('portal.offer');
    Route::get('ofertas/{number}/presentacion', [PortalOfferController::class, 'deck'])->name('portal.offer.deck');
    Route::post('ofertas/{number}/paquetes/{package}/aceptar', [PortalOfferController::class, 'accept'])
        ->whereNumber('package')->middleware('throttle:30,1')->name('portal.offer.accept');
    Route::post('ofertas/{number}/paquetes/{package}/rechazar', [PortalOfferController::class, 'reject'])
        ->whereNumber('package')->middleware('throttle:30,1')->name('portal.offer.reject');
});

// Support screenshots: staff of the workspace or the project's client.
Route::middleware(['web', 'auth'])->get('support/files/{file}', SupportFileController::class)
    ->whereNumber('file')->name('support.files.show');

// Embeddable support widget: public and stateless (no `web` group, so no
// session, cookies or CSRF on third-party sites). Kept under /widget, not
// /api, so the global CORS config doesn't answer for it.
Route::get('widget/v1.js', WidgetScriptController::class)->name('widget.script');
Route::options('widget/v1/{key}/tickets', [WidgetTicketController::class, 'preflight'])->name('widget.tickets.preflight');
Route::post('widget/v1/{key}/tickets', [WidgetTicketController::class, 'store'])->name('widget.tickets.store');
