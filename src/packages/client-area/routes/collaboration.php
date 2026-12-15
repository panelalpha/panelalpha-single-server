<?php

use Illuminate\Support\Facades\Route;
use PanelAlpha\ClientArea\Http\Controllers\Project\CollaborationLinkController;

/*
 * Atarim collaboration link: a panel-built URL with no Engine call, mounted
 * under `/api` with `api` + `auth`. The old route carried
 * `general.collaboration`; axios rewrites the CA's
 * `/instances/{id}/collaboration-link` to `/projects`.
 */
Route::get('/projects/{application}/collaboration-link', CollaborationLinkController::class)
    ->whereNumber('application')
    ->middleware('privilege:general.collaboration')
    ->name('client-area.projects.collaboration_link');
