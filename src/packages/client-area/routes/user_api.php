<?php

use Illuminate\Support\Facades\Route;
use PanelAlpha\ApiKeys\Gate\ApiKeyGate;
use PanelAlpha\ClientArea\Http\Controllers\UserApi\UserApiDocsController;
use PanelAlpha\ClientArea\Http\Controllers\UserApi\UserApiTokenController;

/*
| The signed-in user's own API tokens (every edition): mounted by the edition
| through `UserApiRegistrar` under the Client Area's `/api` stack (session,
| `auth`, `activity`). `{id}` is the panel's token id; another user's token is
| a 404.
|
| The catalogue and the OpenAPI document are also every REST key's to read,
| whatever it is limited to ({@see ApiKeyGate::EVERY_KEY}): a script reads
| the API it is to follow.
*/
Route::get('/user-api/status', [UserApiTokenController::class, 'status'])->name('user-api.status');
Route::get('/user-api/tokens', [UserApiTokenController::class, 'index'])->name('user-api.tokens.index');
Route::post('/user-api/tokens', [UserApiTokenController::class, 'store'])
    ->defaults('activity', 'user.api.tokens.store')
    ->name('user-api.tokens.store');
Route::put('/user-api/tokens/{id}/permissions', [UserApiTokenController::class, 'updatePermissions'])
    ->whereNumber('id')
    ->defaults('activity', 'user.api.tokens.permissions')
    ->name('user-api.tokens.permissions');
Route::put('/user-api/tokens/{id}/projects', [UserApiTokenController::class, 'updateProjects'])
    ->whereNumber('id')
    ->defaults('activity', 'user.api.tokens.projects')
    ->name('user-api.tokens.projects');
Route::get('/user-api/projects', [UserApiTokenController::class, 'projects'])->name('user-api.projects');
Route::put('/user-api/tokens/{id}/revoke', [UserApiTokenController::class, 'revoke'])
    ->whereNumber('id')
    ->defaults('activity', 'user.api.tokens.revoke')
    ->name('user-api.tokens.revoke');
Route::delete('/user-api/tokens/{id}', [UserApiTokenController::class, 'destroy'])
    ->whereNumber('id')
    ->defaults('activity', 'user.api.tokens.destroy')
    ->name('user-api.tokens.destroy');
Route::get('/user-api/activity', [UserApiTokenController::class, 'activity'])->name('user-api.activity');
Route::get('/user-api/catalogue', [UserApiTokenController::class, 'catalogue'])
    ->defaults(ApiKeyGate::EVERY_KEY, true)
    ->name('user-api.catalogue');
Route::get('/user-api/openapi.json', UserApiDocsController::class)
    ->defaults(ApiKeyGate::EVERY_KEY, true)
    ->name('user-api.openapi');
