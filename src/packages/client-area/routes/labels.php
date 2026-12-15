<?php

use Illuminate\Support\Facades\Route;
use PanelAlpha\ClientArea\Http\Controllers\Project\ProjectLabelController;

/*
 * Panel-only labels on one project, mounted through `ClientAreaRoutes::group()`
 * (`activity`, `privilege:`).
 */

Route::post('/projects/{application}/labels', [ProjectLabelController::class, 'assign'])
    ->whereNumber('application')
    ->middleware('privilege:general.manage_labels')
    ->name('client-area.projects.labels.assign');

Route::delete('/projects/{application}/labels', [ProjectLabelController::class, 'unassign'])
    ->whereNumber('application')
    ->middleware('privilege:general.manage_labels')
    ->name('client-area.projects.labels.unassign');
