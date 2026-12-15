<?php

use Illuminate\Support\Facades\Route;
use PanelAlpha\Community\Http\Controllers\UpgradeController;

Route::post('start', [UpgradeController::class, 'start'])->middleware(['refuse-in-demo', 'community.single-user'])->name('community.upgrade.start');
