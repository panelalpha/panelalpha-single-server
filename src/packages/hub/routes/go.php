<?php

use Illuminate\Support\Facades\Route;
use PanelAlpha\Hub\Http\Controllers\GoCatalogController;

Route::get('/', [GoCatalogController::class, 'status'])->name('go.status');
Route::get('apps', [GoCatalogController::class, 'apps'])->name('go.apps');
Route::get('search', [GoCatalogController::class, 'search'])->name('go.search');
Route::get('categories', [GoCatalogController::class, 'categories'])->name('go.categories');
Route::get('apps/{slug}', [GoCatalogController::class, 'show'])->name('go.app');
