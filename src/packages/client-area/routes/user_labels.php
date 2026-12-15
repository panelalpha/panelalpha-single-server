<?php

use Illuminate\Support\Facades\Route;
use PanelAlpha\ClientArea\Http\Controllers\Labels\LabelController;

/*
 * The user's labels (panel-only), next to the per-project label routes in
 * `labels.php`. Mounted under `/api` with `api` + `auth` only, so they record
 * no activity.
 */
Route::get('/labels', [LabelController::class, 'index'])->name('client-area.labels.index');
Route::post('/labels', [LabelController::class, 'store'])->name('client-area.labels.store');
Route::delete('/labels', [LabelController::class, 'destroy'])->name('client-area.labels.destroy');
