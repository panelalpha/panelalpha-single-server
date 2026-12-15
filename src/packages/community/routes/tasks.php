<?php

use Illuminate\Support\Facades\Route;
use PanelAlpha\ClientArea\Http\Controllers\TasksController;

Route::get('/', [TasksController::class, 'index'])->name('community.tasks.index');
Route::get('/{task}/logs', [TasksController::class, 'logs'])
    ->where('task', '[0-9]+(?::[0-9]+)?')
    ->name('community.tasks.logs');
