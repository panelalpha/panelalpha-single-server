<?php

/*
| WordPress management for a project, backed by the Engine
| `[wp]` endpoints. Writes keep the old `wordpress.*` privileges. Most reads
| stay open to every collaborator; the lists of wp-config.php, the plugins,
| the themes and the users need a privilege of a page that shows them, as a
| view-only share sees none of those pages. The writes that change the site refuse
| with the busy 409 while a restore or a push replaces the project
| (RefuseWhileProjectReplaced).
*/

use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;
use PanelAlpha\ClientArea\Http\Controllers\Project\BackupController;
use PanelAlpha\ClientArea\Http\Controllers\Project\EdgeCacheController;
use PanelAlpha\ClientArea\Http\Controllers\Project\WordPressController;
use PanelAlpha\ClientArea\Http\Controllers\Project\WordPressMcpController;
use PanelAlpha\ClientArea\Http\Middleware\RefuseOtherWordPressUsers;
use PanelAlpha\ClientArea\Http\Middleware\RefuseWhileProjectReplaced;
use PanelAlpha\EngineClient\Api\WordPressApi;

Route::prefix('projects/{application}')
    ->whereNumber('application')
    ->group(function (): void {
        Route::get('/wordpress/updates', [WordPressController::class, 'updates'])
            ->name('client-area.projects.wordpress.updates');

        Route::get('/wordpress/maintenance-mode', [WordPressController::class, 'maintenanceMode'])
            ->name('client-area.projects.wordpress.maintenance.show');
        Route::put('/wordpress/maintenance-mode', [WordPressController::class, 'setMaintenanceMode'])
            ->middleware(['privilege:wordpress.manage_maintenance_mode', RefuseWhileProjectReplaced::class])
            ->name('client-area.projects.wordpress.maintenance.update');

        // The WordPress MCP page (old `McpController`): the read stays
        // unprivileged, the enable and disable need `wordpress.manage_mcp`.
        Route::get('/wordpress/mcp', [WordPressMcpController::class, 'show'])
            ->name('client-area.projects.wordpress.mcp.show');
        Route::post('/wordpress/mcp', [WordPressMcpController::class, 'store'])
            ->middleware('privilege:wordpress.manage_mcp')
            ->name('client-area.projects.wordpress.mcp.enable');
        Route::delete('/wordpress/mcp', [WordPressMcpController::class, 'destroy'])
            ->middleware('privilege:wordpress.manage_mcp')
            ->name('client-area.projects.wordpress.mcp.disable');

        Route::get('/wordpress/debug-mode', [WordPressController::class, 'debugMode'])
            ->name('client-area.projects.wordpress.debug.show');
        Route::put('/wordpress/debug-mode', [WordPressController::class, 'setDebugMode'])
            ->middleware(['privilege:wordpress.manage_debug_mode', RefuseWhileProjectReplaced::class])
            ->name('client-area.projects.wordpress.debug.update');

        Route::get('/wordpress/search-engine-indexing', [WordPressController::class, 'searchEngineIndexing'])
            ->name('client-area.projects.wordpress.indexing.show');
        // Also `wordpress.manage_security`: a write of the Security page, which
        // a plan can switch off (Privileges::SEARCH_ENGINE_INDEXING; the old API
        // took it anyway).
        Route::put('/wordpress/search-engine-indexing', [WordPressController::class, 'setSearchEngineIndexing'])
            ->middleware(['privilege:wordpress.manage_search_engine_indexing', 'privilege:wordpress.manage_security', RefuseWhileProjectReplaced::class])
            ->name('client-area.projects.wordpress.indexing.update');

        // The Edge Cache page (old `EdgeCacheController`): WP Cloud only, a
        // project on another server is refused with a 422. The read stays
        // unprivileged; the writes need `wordpress.manage_edge_cache`.
        Route::get('/wordpress/edge-cache', [EdgeCacheController::class, 'show'])
            ->name('client-area.projects.wordpress.edge_cache.show');
        Route::put('/wordpress/edge-cache', [EdgeCacheController::class, 'update'])
            ->middleware('privilege:wordpress.manage_edge_cache')
            ->name('client-area.projects.wordpress.edge_cache.update');
        Route::put('/wordpress/edge-cache/purge', [EdgeCacheController::class, 'purge'])
            ->middleware('privilege:wordpress.manage_edge_cache')
            ->name('client-area.projects.wordpress.edge_cache.purge');
        Route::put('/wordpress/edge-cache/defensive-mode', [EdgeCacheController::class, 'defensiveMode'])
            ->middleware('privilege:wordpress.manage_edge_cache')
            ->name('client-area.projects.wordpress.edge_cache.defensive_mode');

        Route::get('/wordpress/auto-update', [WordPressController::class, 'autoUpdate'])
            ->name('client-area.projects.wordpress.auto_update.show');
        Route::put('/wordpress/auto-update', [WordPressController::class, 'setAutoUpdate'])
            ->middleware(['privilege:wordpress.manage_auto_update', RefuseWhileProjectReplaced::class])
            ->name('client-area.projects.wordpress.auto_update.update');

        Route::get('/wordpress/plugins', [WordPressController::class, 'plugins'])
            ->middleware('privilege:wordpress.manage_plugins')
            ->name('client-area.projects.wordpress.plugins.index');
        // A term may hold a `/` (the CA sends it encoded, but routing sees it
        // decoded), so the parameter takes the rest of the path.
        Route::get('/wordpress/plugins/new/search/{term}', [WordPressController::class, 'searchPlugins'])
            ->where('term', '.+')
            ->name('client-area.projects.wordpress.plugins.search');
        // The admin's packages (old showFromPackagesList, no privilege): an
        // empty list in Community, the plan's in the paid product.
        Route::get('/wordpress/plugins/new/featured', [WordPressController::class, 'featuredPlugins'])
            ->name('client-area.projects.wordpress.plugins.featured');
        Route::put('/wordpress/plugins/{plugin}/activate', [WordPressController::class, 'activatePlugin'])
            ->where('plugin', '[^/]+')
            ->middleware(['privilege:wordpress.manage_plugins', RefuseWhileProjectReplaced::class])
            ->name('client-area.projects.wordpress.plugins.activate');
        Route::put('/wordpress/plugins/{plugin}/deactivate', [WordPressController::class, 'deactivatePlugin'])
            ->where('plugin', '[^/]+')
            ->middleware(['privilege:wordpress.manage_plugins', RefuseWhileProjectReplaced::class])
            ->name('client-area.projects.wordpress.plugins.deactivate');
        Route::put('/wordpress/plugins/{plugin}/update', [WordPressController::class, 'updatePlugin'])
            ->where('plugin', '[^/]+')
            ->middleware(['privilege:wordpress.manage_plugins', RefuseWhileProjectReplaced::class])
            ->name('client-area.projects.wordpress.plugins.update');
        Route::delete('/wordpress/plugins/{plugin}', [WordPressController::class, 'deletePlugin'])
            ->where('plugin', '[^/]+')
            ->middleware(['privilege:wordpress.manage_plugins', RefuseWhileProjectReplaced::class])
            ->name('client-area.projects.wordpress.plugins.destroy');
        Route::post('/wordpress/plugins/new/{name}/install', [WordPressController::class, 'installPlugin'])
            ->where('name', '[^/]+')
            ->middleware(['privilege:wordpress.manage_plugins', RefuseWhileProjectReplaced::class])
            ->name('client-area.projects.wordpress.plugins.install');

        Route::get('/wordpress/themes', [WordPressController::class, 'themes'])
            ->middleware('privilege:wordpress.manage_themes')
            ->name('client-area.projects.wordpress.themes.index');
        Route::get('/wordpress/themes/new/search/{term}', [WordPressController::class, 'searchThemes'])
            ->where('term', '.+')
            ->name('client-area.projects.wordpress.themes.search');
        Route::get('/wordpress/themes/new/featured', [WordPressController::class, 'featuredThemes'])
            ->name('client-area.projects.wordpress.themes.featured');
        // The CA builds this one by hand for an `<img>`, so it gets an
        // `/instances/...` alias below (old instance.get_screenshot). It comes
        // after the search, which a nested theme's `new/search` would match.
        Route::get('/wordpress/themes/{theme}/screenshot', [WordPressController::class, 'themeScreenshot'])
            ->where('theme', '[A-Za-z0-9._-]+|'.WordPressApi::NESTED_THEME)
            ->name('client-area.projects.wordpress.themes.screenshot');
        Route::put('/wordpress/themes/{theme}/activate', [WordPressController::class, 'activateTheme'])
            ->where('theme', '[^/]+|'.WordPressApi::NESTED_THEME)
            ->middleware(['privilege:wordpress.manage_themes', RefuseWhileProjectReplaced::class])
            ->name('client-area.projects.wordpress.themes.activate');
        Route::put('/wordpress/themes/{theme}/update', [WordPressController::class, 'updateTheme'])
            ->where('theme', '[^/]+|'.WordPressApi::NESTED_THEME)
            ->middleware(['privilege:wordpress.manage_themes', RefuseWhileProjectReplaced::class])
            ->name('client-area.projects.wordpress.themes.update');
        Route::delete('/wordpress/themes/{theme}', [WordPressController::class, 'deleteTheme'])
            ->where('theme', '[^/]+|'.WordPressApi::NESTED_THEME)
            ->middleware(['privilege:wordpress.manage_themes', RefuseWhileProjectReplaced::class])
            ->name('client-area.projects.wordpress.themes.destroy');
        Route::post('/wordpress/themes/new/{name}/install', [WordPressController::class, 'installTheme'])
            ->where('name', '[^/]+')
            ->middleware(['privilege:wordpress.manage_themes', RefuseWhileProjectReplaced::class])
            ->name('client-area.projects.wordpress.themes.install');

        Route::put('/wordpress/update', [WordPressController::class, 'updateCore'])
            ->middleware(['privilege:wordpress.update', RefuseWhileProjectReplaced::class])
            ->name('client-area.projects.wordpress.core.update');

        // Config.
        Route::get('/wordpress/config', [WordPressController::class, 'config'])
            ->middleware('privilege:wordpress.manage_config')
            ->name('client-area.projects.wordpress.config.index');
        Route::post('/wordpress/config', [WordPressController::class, 'createConfig'])
            ->middleware(['privilege:wordpress.manage_config', RefuseWhileProjectReplaced::class])
            ->name('client-area.projects.wordpress.config.store');
        Route::put('/wordpress/config/{name}', [WordPressController::class, 'setConfig'])
            ->where('name', '[A-Za-z0-9_]+')
            ->middleware(['privilege:wordpress.manage_config', RefuseWhileProjectReplaced::class])
            ->name('client-area.projects.wordpress.config.update');
        Route::delete('/wordpress/config/{name}', [WordPressController::class, 'deleteConfig'])
            ->where('name', '[A-Za-z0-9_]+')
            ->middleware(['privilege:wordpress.manage_config', RefuseWhileProjectReplaced::class])
            ->name('client-area.projects.wordpress.config.destroy');

        // The value of one masked secret (the database password and the
        // wp-config keys and salts). The same privilege that shows the
        // Installation Details card, a recent password confirmation and a
        // logged request; every attempt is recorded by `log-secret-reveal`.
        Route::post('/secrets/reveal', [WordPressController::class, 'revealSecret'])
            ->middleware(['refuse-in-demo', 'log-secret-reveal', 'privilege:wordpress.view_installation_details', RequirePassword::using(null, (int) config('auth.password_confirm_2fa_seconds')), 'throttle:secrets-reveal'])
            ->name('client-area.projects.wordpress.secrets_reveal');

        // Users.
        // Also the SSO picker's list and the share dialog's WordPress-user choice.
        Route::get('/wordpress/users', [WordPressController::class, 'users'])
            ->middleware('privilege:wordpress.manage_users,wordpress.create_sso_link,general.manage_shared_access')
            ->name('client-area.projects.wordpress.users.index');
        Route::post('/wordpress/users', [WordPressController::class, 'createUser'])
            ->middleware(['privilege:wordpress.manage_users', RefuseOtherWordPressUsers::class, RefuseWhileProjectReplaced::class])
            ->name('client-area.projects.wordpress.users.store');
        // A WordPress user id is a positive integer: WP-CLI casts `3.9` to user
        // 3 and the Engine's router refuses ` 6`, so anything else is the
        // route's 404. The CA deletes by the user's e-mail address, which the
        // delete also takes.
        Route::put('/wordpress/users/{userId}', [WordPressController::class, 'updateUser'])
            ->where('userId', '[1-9][0-9]*')
            ->middleware(['privilege:wordpress.manage_users', RefuseOtherWordPressUsers::class, RefuseWhileProjectReplaced::class])
            ->name('client-area.projects.wordpress.users.update');
        Route::delete('/wordpress/users/{userId}', [WordPressController::class, 'deleteUser'])
            ->where('userId', '[1-9][0-9]*|[^/\\s@]+@[^/\\s@]+')
            ->middleware(['privilege:wordpress.manage_users', RefuseOtherWordPressUsers::class, RefuseWhileProjectReplaced::class])
            ->name('client-area.projects.wordpress.users.destroy');
        Route::put('/wordpress/users/{userId}/reset-password', [WordPressController::class, 'resetUserPassword'])
            ->where('userId', '[1-9][0-9]*')
            ->middleware(['privilege:wordpress.manage_users', RefuseOtherWordPressUsers::class, RefuseWhileProjectReplaced::class])
            ->name('client-area.projects.wordpress.users.reset_password');
        // The CA posts the WP user in the body: {user: <id|login>}.
        Route::post('/sso-url', [WordPressController::class, 'userSsoUrl'])
            ->middleware(['refuse-in-demo', 'privilege:wordpress.create_sso_link'])
            ->name('client-area.projects.wordpress.sso_url');

        Route::put('/wordpress/site-name', [WordPressController::class, 'setSiteName'])
            ->middleware(['privilege:wordpress.update_site_name', RefuseWhileProjectReplaced::class])
            ->name('client-area.projects.wordpress.site_name');
        Route::put('/clear-cache', [WordPressController::class, 'clearCache'])
            ->middleware('privilege:wordpress.clear_cache')
            ->name('client-area.projects.wordpress.clear_cache');

        Route::get('/installation-details', [WordPressController::class, 'installationDetails'])
            ->name('client-area.projects.wordpress.installation_details');
        // Backups. The list names every backup's databases and items, so it
        // takes the backups privilege; the automatic-backup read was
        // unprivileged; the writes and the item download keep the old
        // WordPress privileges.
        Route::get('/wordpress/backups', [BackupController::class, 'index'])
            ->middleware('privilege:wordpress.manage_backups')
            ->name('client-area.projects.wordpress.backups.index');
        Route::post('/wordpress/backups', [BackupController::class, 'store'])
            ->middleware('privilege:wordpress.manage_backups')
            ->name('client-area.projects.wordpress.backups.store');
        // The CA builds the download URL by hand (`BackupActionsMixin.js:439`).
        Route::get('/wordpress/backups/{backupId}/item/{itemId}/download', [BackupController::class, 'download'])
            ->whereNumber('backupId')->whereNumber('itemId')
            ->middleware('privilege:wordpress.manage_backups')
            ->name('client-area.projects.wordpress.backups.download');
        // "Restore Latest Backup": the backup it picks takes the list's
        // privilege, the restore the restore route's.
        Route::get('/wordpress/backups/latest', [BackupController::class, 'latest'])
            ->middleware('privilege:wordpress.manage_backups')
            ->name('client-area.projects.wordpress.backups.latest');
        Route::put('/wordpress/backups/latest/restore', [BackupController::class, 'restoreLatest'])
            ->middleware('privilege:wordpress.manage_backups')
            ->name('client-area.projects.wordpress.backups.restore_latest');
        Route::put('/wordpress/backups/{backupId}/restore', [BackupController::class, 'restore'])
            ->whereNumber('backupId')
            ->middleware('privilege:wordpress.manage_backups')
            ->name('client-area.projects.wordpress.backups.restore');
        Route::delete('/wordpress/backups/{backupId}', [BackupController::class, 'destroy'])
            ->whereNumber('backupId')
            ->middleware('privilege:wordpress.manage_backups')
            ->name('client-area.projects.wordpress.backups.destroy');
        Route::get('/wordpress/automatic-backup', [BackupController::class, 'automaticBackup'])
            ->name('client-area.projects.wordpress.automatic_backup.show');
        Route::put('/wordpress/automatic-backup', [BackupController::class, 'updateAutomaticBackup'])
            ->middleware('privilege:wordpress.manage_auto_backup')
            ->name('client-area.projects.wordpress.automatic_backup.update');
    });

// The theme screenshot URL is built by hand and never rewritten.
Route::get('/instances/{application}/wordpress/themes/{theme}/screenshot', [WordPressController::class, 'themeScreenshot'])
    ->whereNumber('application')
    ->where('theme', '[A-Za-z0-9._-]+|'.WordPressApi::NESTED_THEME)
    ->name('client-area.instances.wordpress.themes.screenshot');

// The backup item download is opened by hand (`window.open`), so it never goes
// through the axios interceptor that rewrites `/instances` to `/projects` – this
// alias is what the CA actually hits.
Route::get('/instances/{application}/wordpress/backups/{backupId}/item/{itemId}/download', [BackupController::class, 'download'])
    ->whereNumber('application')->whereNumber('backupId')->whereNumber('itemId')
    ->middleware('privilege:wordpress.manage_backups')
    ->name('client-area.instances.wordpress.backups.download');
