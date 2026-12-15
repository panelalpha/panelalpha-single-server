<?php

use Illuminate\Support\Facades\Route;
use PanelAlpha\Community\Http\Controllers\HubConnectController;

// A guest may connect while the first-run setup is required (`community.hub-access`).
// A demo panel pairs with no Hub and leaves its pairing alone (`refuse-in-demo`).
// The status reads stored settings only and every page's Hub pill asks for it, so it has its own, wider limit
// (`community.hub-status`); the pairing actions share `community.hub`.
Route::middleware('community.hub-access')->group(function (): void {
    Route::get('/', [HubConnectController::class, 'status'])->middleware(['throttle:community.hub-status', 'community.single-user'])->name('community.hub.status');
    Route::middleware('throttle:community.hub')->group(function (): void {
        Route::post('start', [HubConnectController::class, 'start'])->middleware(['refuse-in-demo', 'throttle:community.hub-start', 'community.single-user'])->name('community.hub.start');
        Route::post('complete', [HubConnectController::class, 'complete'])->middleware(['refuse-in-demo', 'community.single-user'])->name('community.hub.complete');
        Route::post('cancel', [HubConnectController::class, 'cancel'])->middleware(['refuse-in-demo', 'community.single-user'])->name('community.hub.cancel');
    });
});
Route::post('disconnect', [HubConnectController::class, 'disconnect'])->middleware(['auth', 'refuse-in-demo', 'throttle:community.hub', 'community.single-user'])->name('community.hub.disconnect');
