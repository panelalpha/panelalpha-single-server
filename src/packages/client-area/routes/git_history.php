<?php

/*
| The git-history route, mounted in `ClientAreaRoutes::group()`. The Engine
| keeps no git operation history; the panel's `git_operations` table backs the
| CA's git log table. Like the old route, the read has no privilege.
*/

use Illuminate\Support\Facades\Route;
use PanelAlpha\ClientArea\Http\Controllers\Project\GitHistoryController;

Route::get('/projects/{application}/git/logs', [GitHistoryController::class, 'logs'])
    ->whereNumber('application')
    ->name('client-area.projects.git.logs');
