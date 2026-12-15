<?php

use Illuminate\Support\Facades\Route;
use PanelAlpha\Community\Http\Controllers\SetupController;

Route::post('community/setup', [SetupController::class, 'store'])->middleware('community.single-user')->name('community.setup.store');
