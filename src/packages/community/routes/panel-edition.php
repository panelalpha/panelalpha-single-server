<?php

use Illuminate\Support\Facades\Route;
use PanelAlpha\Community\Http\Controllers\PanelEditionController;

Route::get('/', [PanelEditionController::class, 'show'])->name('community.panel_edition.show');
Route::post('/', [PanelEditionController::class, 'update'])->middleware(['refuse-in-demo', 'throttle:community.panel-edition'])->name('community.panel_edition.update');
