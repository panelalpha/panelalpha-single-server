<?php

use Illuminate\Support\Facades\Route;
use PanelAlpha\Community\Http\Controllers\ApiAccessController;

// The read also answers whom `/home` lets choose a Connect AI token's commands; the switches stay the owner's.
Route::get('/api-access', [ApiAccessController::class, 'show'])->middleware('connect-ai.commands')->name('community.api_access.show');
Route::put('/api-access', [ApiAccessController::class, 'update'])->middleware('community.single-user')->name('community.api_access.update');
