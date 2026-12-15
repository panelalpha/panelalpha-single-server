<?php

use Illuminate\Support\Facades\Route;
use PanelAlpha\ClientArea\Http\Controllers\Project\DeployHistoryController;
use PanelAlpha\ClientArea\Projects\DeployHistoryService;

/*
 * Deploy-log history and the live deploy view, read from the Engine. Only the
 * /projects route exists: the CA's hand-built download URL goes through the
 * axios /instances rewrite. The privileges are the old deploy-log reads'.
 *
 * `{logId}` is an Engine deploy id or a stored task tail
 * (`DeployHistoryService::LOG_ID_PATTERN`).
 */

Route::get('/projects/{application}/deploy-logs', [DeployHistoryController::class, 'index'])
    ->whereNumber('application')
    ->middleware('privilege:general.view_logs')
    ->name('client-area.projects.deploy_logs.index');
Route::get('/projects/{application}/deploy-logs/live', [DeployHistoryController::class, 'live'])
    ->whereNumber('application')
    ->middleware('privilege:general.view_logs')
    ->name('client-area.projects.deploy_logs.live');
Route::get('/projects/{application}/deploy-logs/{logId}', [DeployHistoryController::class, 'show'])
    ->whereNumber('application')->where('logId', DeployHistoryService::LOG_ID_PATTERN)
    ->middleware('privilege:general.view_logs')
    ->name('client-area.projects.deploy_logs.show');
Route::get('/projects/{application}/deploy-logs/{logId}/download', [DeployHistoryController::class, 'download'])
    ->whereNumber('application')->where('logId', DeployHistoryService::LOG_ID_PATTERN)
    ->middleware('privilege:general.view_logs')
    ->name('client-area.projects.deploy_logs.download');
