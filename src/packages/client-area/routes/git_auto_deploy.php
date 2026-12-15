<?php

/*
| The auto-deploy route (the panel registers the provider webhook itself, as
| the old panel did), mounted in `ClientAreaRoutes::group()`; `ActivityActionMap`
| records its `client-area.*` name. The privilege is the old route's
| `general.manage_git`.
*/

use Illuminate\Support\Facades\Route;
use PanelAlpha\ClientArea\Http\Controllers\Project\GitAutoDeployController;

Route::put('/projects/{application}/auto-deploy', [GitAutoDeployController::class, 'toggleAutoDeploy'])
    ->whereNumber('application')
    ->middleware('privilege:general.manage_git')
    ->name('client-area.projects.git.auto_deploy');
