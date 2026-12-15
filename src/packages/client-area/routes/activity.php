<?php

use Illuminate\Support\Facades\Route;
use PanelAlpha\ClientArea\Http\Controllers\Project\ActivityLogController;

/*
 * Panel-side activity history, mounted through `ClientAreaRoutes::group()`.
 */

Route::get('/projects/{application}/logs', [ActivityLogController::class, 'index'])
    ->whereNumber('application')
    // The old route carried `general.view_logs`.
    ->middleware('privilege:general.view_logs')
    ->name('client-area.projects.logs');
