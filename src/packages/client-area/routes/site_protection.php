<?php

/*
| A project's site protection, every edition: the site password and the IP
| allow/deny rules the host proxy enforces. The read is unprivileged like the
| Security page's; the writes use `wordpress.manage_security`, the page's
| privilege, which a plan can switch off.
*/

use Illuminate\Support\Facades\Route;
use PanelAlpha\ClientArea\Http\Controllers\Hosting\SiteProtectionController;

Route::get('/projects/{application}/site-protection', [SiteProtectionController::class, 'show'])
    ->whereNumber('application')
    ->name('client-area.projects.site_protection.show');
Route::put('/projects/{application}/site-protection/password', [SiteProtectionController::class, 'setPassword'])
    ->whereNumber('application')
    ->middleware('privilege:wordpress.manage_security')
    ->name('client-area.projects.site_protection.password.update');
Route::delete('/projects/{application}/site-protection/password', [SiteProtectionController::class, 'removePassword'])
    ->whereNumber('application')
    ->middleware('privilege:wordpress.manage_security')
    ->name('client-area.projects.site_protection.password.destroy');
Route::post('/projects/{application}/site-protection/ip-rules', [SiteProtectionController::class, 'storeRule'])
    ->whereNumber('application')
    ->middleware('privilege:wordpress.manage_security')
    ->name('client-area.projects.site_protection.ip_rules.store');
Route::delete('/projects/{application}/site-protection/ip-rules/{rule}', [SiteProtectionController::class, 'destroyRule'])
    ->whereNumber('application')
    ->where('rule', '[A-Za-z0-9_-]+')
    ->middleware('privilege:wordpress.manage_security')
    ->name('client-area.projects.site_protection.ip_rules.destroy');
