<?php

/*
| Onboarding catalog routes, mounted in `ClientAreaRoutes::group()`.
*/

use Illuminate\Support\Facades\Route;
use PanelAlpha\ClientArea\Http\Controllers\Project\OnboardingCatalogController;

// The WordPress versions the onboarding form offers; the CA builds
// `/instances/wordpress-versions`, so both spellings are registered. A fixed
// third-party host (api.wordpress.org), so not throttled, like the old route.
Route::get('/projects/wordpress-versions', [OnboardingCatalogController::class, 'wordpressVersions'])
    ->name('client-area.projects.wordpress_versions');
Route::get('/instances/wordpress-versions', [OnboardingCatalogController::class, 'wordpressVersions'])
    ->name('client-area.instances.wordpress_versions');

// The onboarding theme browser; the CA builds `/instances/onboarding/themes`.
// Fixed wordpress.org host – no `throttle:outbound`.
Route::get('/projects/onboarding/themes', [OnboardingCatalogController::class, 'themes'])
    ->name('client-area.projects.onboarding.themes');
Route::get('/instances/onboarding/themes', [OnboardingCatalogController::class, 'themes'])
    ->name('client-area.instances.onboarding.themes');
