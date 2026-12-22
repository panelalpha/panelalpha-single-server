<?php

namespace PanelAlpha\ClientArea\Projects;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PanelAlpha\EngineClient\Api\DomainsApi;
use PanelAlpha\EngineClient\Api\FilesApi;
use PanelAlpha\EngineClient\Api\MysqlApi;
use PanelAlpha\EngineClient\Api\WordPressApi;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;
use PanelAlpha\ClientArea\Contracts\ProjectFeaturedItems;
use PanelAlpha\ClientArea\Contracts\WordPressBlacklist;
use PanelAlpha\ClientArea\Hosting\BackupService;
use PanelAlpha\ClientArea\Hosting\DocumentRootResolver;
use PanelAlpha\ClientArea\Hosting\WordPressConstants;
use PanelAlpha\ClientArea\Http\Presenters\WordPress\PluginPresenter;
use PanelAlpha\ClientArea\Http\Presenters\WordPress\ThemePresenter;
use PanelAlpha\ClientArea\Jobs\WordPress\RunWordPressActionJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressAsyncStatus;
use PanelAlpha\ClientArea\Support\DemoMode;
use PanelAlpha\ClientArea\Support\EngineText;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\Support\WordPressSlugs;
use PanelAlpha\ClientArea\Support\PhpIdentifier;

/**
 * WordPress management for one project, backed by the
 * Engine `[wp]` endpoints. The CA's "updates" view combines core status, core
 * updates, plugin and theme lists.
 */
final class WordPressService
{
    /** A slug in another case than wordpress.org's, which WP-CLI does not find. */
    public const NOT_LOWER_CASE = '"%s" is not a wordpress.org name: those are lower case, such as "%s".';

    /** WP-CLI never deletes the theme in use. */
    public const ACTIVE_THEME_REFUSAL = 'The active theme cannot be removed.';

    public const CONFIG_EXISTS_REFUSAL = '%s is already in wp-config.php. Edit it instead.';

    public const CONFIG_TYPE_REFUSAL = '%s is a %s in wp-config.php; its type cannot be changed.';

    /**
     * The 1.x panel's refusals of what the plan forbids, word for word.
     */
    public const PLUGIN_INSTALL_REFUSAL = 'Plugin "%s" is blacklisted and cannot be installed.';

    public const THEME_INSTALL_REFUSAL = 'Theme "%s" is blacklisted and cannot be installed.';

    /** A core "update" to an older release: the Engine refuses it, since WordPress migrates its database up only. */
    public const CORE_DOWNGRADE_REFUSAL = 'WordPress %s is installed, which is newer than %s. WordPress cannot be downgraded.';

    /** A core "update" to the release already installed: WP-CLI changes nothing, yet the update was mailed as done. */
    public const CORE_ALREADY_INSTALLED = 'WordPress %s is already installed, so there is nothing to update.';

    /** A core update to `latest` on a site that is offered no newer release. */
    public const CORE_UP_TO_DATE = 'WordPress %s is the newest release offered for this site, so there is nothing to update.';

    public const PLUGIN_ACTIVATION_REFUSAL = 'Plugin "%s" is blacklisted and cannot be activated.';

    /**
     * A delete whose files went but whose uninstall did not run: settings, dropins or constants the plugin's uninstall
     * removes may be left behind. The reason is WordPress's, as one plain sentence ({@see self::uninstallWarning()}).
     */
    public const UNINSTALL_DID_NOT_RUN = "The plugin '%s' was deleted, but its uninstall did not run, so settings it keeps may be left behind. %s";

    /**
     * A delete WordPress did not carry out: the plugin is still listed afterwards, so the panel
     * says so instead of "Plugin has been deleted".
     */
    public const PLUGIN_STILL_INSTALLED = "The plugin '%s' is still installed: WordPress did not delete it. Try again, or remove its folder from wp-content/plugins.";

    public const string DELETE_LOCK = 'client-area:wordpress-delete:';

    /** Longer than the Engine calls of one delete take. */
    private const int DELETE_LOCK_SECONDS = 180;

    public const string DELETE_RUNNING = "The %s '%s' is already being deleted. Wait until that has finished.";

    public function __construct(
        private readonly PluginPresenter $plugins,
        private readonly ThemePresenter $themes,
        private readonly DocumentRootResolver $documentRoot,
        private readonly ProjectFeaturedItems $featured,
        private readonly BackupService $backups,
        private readonly WordPressBlacklist $blacklist,
        private readonly WordPressAsyncStatuses $statuses,
        private readonly ProjectBusyGuard $busy,
    ) {}

    /**
     * The Engine client of one project's `wp/*` calls, bound to the install the
     * panel made: without its directory the Engine reads the main domain's
     * document root, where a subdirectory install has no WordPress.
     */
    private function api(Application $application): WordPressApi
    {
        return new WordPressApi($application->engine(), $application->wordpressInstallPath());
    }

    /**
     * The featured plugins the project does not have yet: the Engine's plugin
     * list is read only when there is something to filter, so Community (no
     * packages) asks the Engine nothing.
     *
     * @return list<array<string, mixed>>
     */
    public function featuredPlugins(Application $application): array
    {
        $items = $this->featured->plugins($application);

        return $items === [] ? [] : self::notInstalled($items, $this->api($application)->plugins($application->engineProject()));
    }

    /**
     * The featured themes the project does not have yet.
     *
     * @return list<array<string, mixed>>
     */
    public function featuredThemes(Application $application): array
    {
        $items = $this->featured->themes($application);

        return $items === [] ? [] : self::notInstalled($items, $this->api($application)->themes($application->engineProject()));
    }

    /**
     * The items whose `slug` is not the `name` of an installed one.
     *
     * @param  list<array<string, mixed>>  $items
     * @param  list<array<string, mixed>>  $installed  the Engine's list
     * @return list<array<string, mixed>>
     */
    private static function notInstalled(array $items, array $installed): array
    {
        $names = [];
        foreach ($installed as $row) {
            $name = Payload::nullableString($row['name'] ?? null);
            if ($name !== null) {
                $names[$name] = true;
            }
            // Installed under another name: WordPress's bundled `hello` ("Hello Dolly") is `hello-dolly`.
            $title = Payload::nullableString($row['title'] ?? null);
            if ($title !== null && $title !== '') {
                $names[Str::slug($title)] = true;
            }
        }

        return array_values(array_filter($items, static fn (array $item): bool => ! isset($names[Payload::string($item['slug'] ?? null)])));
    }

    /** How long the theme screenshots of a page share one document root lookup. */
    public const int SCREENSHOT_DOCROOT_SECONDS = 60;

    /**
     * The theme's screenshot as the CA's `<img>` asks for it:
     * `{docroot}/wp-content/themes/{t}/screenshot.png|.jpg` read through
     * `files/download`. null when the theme ships none. The theme name is
     * already whitelisted by the route, and the path stays inside the project home.
     *
     * Every card of the Themes page asks for one, so each costs as little as it
     * can: the download is asked for straight away (a missing file is a cheap
     * 404, while `files/exists` runs a `docker compose exec`), and the document
     * root is shared by the page's screenshots for
     * {@see self::SCREENSHOT_DOCROOT_SECONDS}.
     */
    public function themeScreenshot(Application $application, string $theme): ?Response
    {
        $files = new FilesApi($application->engine());
        $docroot = Cache::remember(
            'client-area:theme-screenshot-docroot:'.$application->id,
            self::SCREENSHOT_DOCROOT_SECONDS,
            fn (): string => $this->documentRoot->documentRoot($application),
        );

        foreach (['png', 'jpg'] as $extension) {
            $path = ($docroot === '' ? '' : $docroot.'/').'wp-content/themes/'.$theme.'/screenshot.'.$extension;

            try {
                return $files->downloadStream($application->engineProject(), $path);
            } catch (EngineRequestException $e) {
                // Engine: core/app/Http/Controllers/User/FileController.php:531-536 (`Invalid path`): no such file.
                if ($e->engineStatus === 404) {
                    continue;
                }
                report($e);

                return null;
            } catch (EngineException $e) {
                report($e);

                return null;
            }
        }

        return null;
    }
    /**
     * @return array<string, mixed>
     */
    public function updates(Application $application): array
    {
        $api = $this->api($application);

        // Reads pass skip_plugins=1 so a broken plugin does not hide the data.
        $core = $api->core($application->engineProject());
        if (! self::hasInstall($core)) {
            return ['wp_version' => null, 'available_updates' => [], 'checked' => false];
        }

        // The CA reads `available_updates` as a sorted list of core version
        // strings (`Instances.js:460`), not an object.
        $versions = [];
        $checked = false;
        if (self::checkable($core)) {
            $checked = true;
            foreach (Payload::objects($api->coreUpdates($application->engineProject())) as $update) {
                $version = Payload::nullableString($update['version'] ?? null);
                if ($version !== null) {
                    $versions[] = $version;
                }
            }
        }

        return [
            'wp_version' => $core['version'] ?? null,
            'available_updates' => $versions,
            'checked' => $checked,
        ];
    }

    /**
     * Whether `wp/core` names a WordPress with a wp-config.php, which the reads below need.
     *
     * @param  array<string, mixed>  $core
     */
    private static function hasInstall(array $core): bool
    {
        $state = Payload::nullableString($core['state'] ?? null);
        if ($state !== null) {
            return $state === 'installed' || $state === 'db_unreachable';
        }

        // An Engine before the `state` key: `installed` false with a version is WordPress whose database is down.
        return ($core['installed'] ?? null) === true || Payload::nullableString($core['version'] ?? null) !== null;
    }

    /**
     * Whether `wp/core` names a WordPress with a wp-config.php whose database
     * cannot be reached.
     *
     * @param  array<string, mixed>  $core
     */
    private static function databaseUnreachable(array $core): bool
    {
        $state = Payload::nullableString($core['state'] ?? null);
        if ($state !== null) {
            return $state === 'db_unreachable';
        }

        // An Engine before the `state` key: `installed` false with a version is WordPress whose database is down.
        return ($core['installed'] ?? null) !== true && Payload::nullableString($core['version'] ?? null) !== null;
    }

    /**
     * Whether a wp-cli command that reads the database can run for this core.
     *
     * @param  array<string, mixed>  $core
     */
    private static function checkable(array $core): bool
    {
        $state = Payload::nullableString($core['state'] ?? null);

        return $state === null ? ($core['installed'] ?? null) === true : $state === 'installed';
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * The CA reads `{status: bool}`.
     *
     * @return array{status: bool}
     */
    public function maintenance(Application $application): array
    {
        $api = $this->api($application);
        if (! self::checkable($api->core($application->engineProject()))) {
            return ['status' => false];
        }

        $data = $api->maintenance($application->engineProject());

        return ['status' => (bool) ($data['enabled'] ?? false)];
    }

    public const string MAINTENANCE_LOCK = 'wordpress-maintenance:';

    public const string USERNAME_FIXED = 'The username of a WordPress user cannot be changed.';

    private const int MAINTENANCE_LOCK_SECONDS = 120;

    /**
     * One switch per project at a time: parallel switches race inside WP-CLI
     * and the losing one would report that maintenance mode did not change.
     *
     * @throws ValidationException 409 while another switch of the project runs
     */
    public function setMaintenance(Application $application, bool $status): void
    {
        $lock = Cache::lock(self::MAINTENANCE_LOCK.$application->id, self::MAINTENANCE_LOCK_SECONDS);
        if (! $lock->get()) {
            throw ValidationException::withMessages(['status' => [EngineText::SAFE_REFUSAL]])->status(409);
        }

        try {
            $this->api($application)->setMaintenance($application->engineProject(), $status);
        } finally {
            $lock->release();
        }
    }

    /**
     * The CA reads `{status: bool}`.
     *
     * @return array{status: bool}
     */
    public function debugMode(Application $application): array
    {
        if (! self::hasInstall($this->api($application)->core($application->engineProject()))) {
            return ['status' => false];
        }

        // One `GET wp/config` list; an undefined WP_DEBUG means false –
        // never a 422.
        return ['status' => $this->enabled($this->configMap($application)['WP_DEBUG'] ?? null)];
    }

    /**
     * The old panel's truthiness for a wp-config value read as a string/bool.
     */
    private function enabled(mixed $value): bool
    {
        return $value === true || $value === 'true' || $value === 1 || $value === '1';
    }

    /**
     * Debug Mode is WP_DEBUG, made safe to turn on: WP_DEBUG alone shows errors
     * to visitors and writes no log. Turning it on also keeps errors off the
     * page (WP_DEBUG_DISPLAY false) and logs them (WP_DEBUG_LOG true:
     * wp-content/debug.log, which the WordPress log view reads). A WP_DEBUG_LOG
     * the site already defines (a path of its own) is kept.
     *
     * Turning it off sets WP_DEBUG false and puts back what turning it on
     * changed, and only that: a constant the panel added is removed, one it
     * changed gets its earlier value (remembered in `debug_mode_restore`). A
     * project switched on before that was remembered is recognised by the pair
     * the panel wrote (WP_DEBUG_LOG true, WP_DEBUG_DISPLAY false).
     *
     * A switch is several reads and writes of wp-config.php, so the project's
     * switches take turns with each other and with the wp-config editor; each
     * reads what the one before it remembered.
     */
    public function setDebugMode(Application $application, bool $status): void
    {
        $this->whileWritingConfig($application, function () use ($application, $status): void {
            $this->switchDebugMode($application->refresh(), $status);
        });
    }

    private function switchDebugMode(Application $application, bool $status): void
    {
        $api = $this->api($application);
        $project = $application->engineProject();
        // Engine `type` is `constant|variable|all` – `boolean` is a 422
        // (core/app/System/…/Config.php).
        $constant = static fn (string $value): array => ['value' => $value, 'raw' => true, 'type' => 'constant'];

        if ($status) {
            $map = $this->configMap($application);
            $changes = ['WP_DEBUG_DISPLAY' => array_key_exists('WP_DEBUG_DISPLAY', $map) ? $map['WP_DEBUG_DISPLAY'] : null];
            $addsLog = ! array_key_exists('WP_DEBUG_LOG', $map);
            if ($addsLog) {
                $changes['WP_DEBUG_LOG'] = null;
            }
            // Remembered before the writes, keeping what an earlier switch on
            // remembered: a parallel one reads the constants this one adds.
            $application->rememberDebugModeRestore($changes);
            $api->setConfig($project, 'WP_DEBUG_DISPLAY', $constant('false'));
            if ($addsLog) {
                $api->setConfig($project, 'WP_DEBUG_LOG', $constant('true'));
            }
            $api->setConfig($project, 'WP_DEBUG', $constant('true'));

            return;
        }

        $api->setConfig($project, 'WP_DEBUG', $constant('false'));
        $restore = $application->debug_mode_restore;
        $claimed = $restore !== null;
        if ($restore === null) {
            $map = $this->configMap($application);
            $restore = ($map['WP_DEBUG_LOG'] ?? null) === 'true' && ($map['WP_DEBUG_DISPLAY'] ?? null) === 'false' ? ['WP_DEBUG_LOG' => null] : [];
        } elseif (! $application->claimDebugModeRestore()) {
            // A parallel switch off read the same changes and puts them back:
            // removing a constant it already removed is WP-CLI's 422 "is not
            // defined", so this one leaves them to it.
            return;
        }
        $left = $restore;
        try {
            foreach ($restore as $name => $previous) {
                if ($previous === null) {
                    $this->deleteDebugConstant($api, $application, (string) $name);
                } else {
                    // A boolean or a number is written as such; anything else (a log path) as a string.
                    $raw = preg_match('/^(?:true|false|-?[0-9]+)$/i', $previous) === 1;
                    $api->setConfig($project, (string) $name, ['value' => $previous, 'raw' => $raw, 'type' => 'constant']);
                }
                unset($left[$name]);
            }
        } catch (\Throwable $e) {
            // The project remembers what is not put back yet, for the next switch off.
            if ($claimed) {
                $application->forceFill(['debug_mode_restore' => $left])->save();
            }

            throw $e;
        }
        $application->forceFill(['debug_mode_restore' => null])->save();
    }

    /**
     * Remove a constant Debug Mode added. The wp-config editor may have deleted
     * it already (WP-CLI's 422 "is not defined"); a constant that is already
     * gone counts as removed.
     */
    private function deleteDebugConstant(WordPressApi $api, Application $application, string $name): void
    {
        try {
            $api->deleteConfig($application->engineProject(), $name, 'constant');
        } catch (EngineValidationException $e) {
            foreach ([$e->getMessage(), ...array_merge(...array_values($e->errors))] as $message) {
                if (is_string($message) && str_contains($message, "'{$name}' is not defined")) {
                    return;
                }
            }

            throw $e;
        }
    }

    /**
     * @return array<string, string>  constant/variable name => value (a boolean as 'true'/'false')
     */
    private function configMap(Application $application): array
    {
        $map = [];
        foreach (Payload::objects($this->api($application)->config($application->engineProject())) as $row) {
            $name = Payload::nullableString($row['name'] ?? null);
            if ($name !== null) {
                // WP-CLI's `config list` answers a boolean constant as a JSON
                // boolean; it is kept as the PHP it is written as, since a cast would
                // turn `false` into '' and break the pair check below.
                $value = $row['value'] ?? null;
                $map[$name] = is_bool($value) ? ($value ? 'true' : 'false') : Payload::string($value);
            }
        }

        return $map;
    }

    /**
     * The CA reads `{disabled: bool}`, so `enabled = !disabled`.
     *
     * @return array{disabled: bool, status: bool}
     */
    public function searchEngineIndexing(Application $application): array
    {
        $data = $this->api($application)->option($application->engineProject(), 'blog_public');

        // The Engine answers `{option, value}` (WpOptionController::show); the
        // body is untrusted, so a 200 without a string value is malformed and
        // must not read as "indexing disabled".
        if (! is_array($data) || ! is_string($data['value'] ?? null)) {
            throw new EngineRequestException(400, 'The Engine did not answer the blog_public option.');
        }

        // `status` is the field the write takes (true = indexing on), beside the CA's `disabled`.
        return ['disabled' => $data['value'] !== '1', 'status' => $data['value'] === '1'];
    }

    public function setSearchEngineIndexing(Application $application, bool $status): void
    {
        $this->api($application)->setOption($application->engineProject(), 'blog_public', [
            'value' => $status ? '1' : '0',
        ]);
    }

    /**
     * Map the Engine's `off`/`on`/`minor` auto-update settings to the CA's
     * `auto_update` (0/1/2), `auto_update_plugins` and `auto_update_themes`
     * (0/1). The Engine `blocked_by` names are passed on as they are (`[]` when absent).
     *
     * `plugins` and `themes` tell whether all, some or none of them have
     * auto-updates enabled, from the Engine's per-item `plugin_items` /
     * `theme_items`. The Engine reports a type as `on` only when every item is
     * enabled, so with some enabled the switch reads off and the CA shows the
     * "partial" text; turning the switch on enables every item.
     *
     * @return array{auto_update: int, auto_update_plugins: int, auto_update_themes: int, updater_blocked_by: list<string>, plugins: 'all'|'partial'|'none', themes: 'all'|'partial'|'none'}
     */
    public function autoUpdate(Application $application): array
    {
        $data = $this->api($application)->autoUpdate($application->engineProject());

        $core = Payload::string($data['core'] ?? null);

        return [
            'auto_update' => $core === 'minor' ? 2 : ($core === 'on' ? 1 : 0),
            'auto_update_plugins' => ($data['plugins'] ?? null) === 'on' ? 1 : 0,
            'auto_update_themes' => ($data['themes'] ?? null) === 'on' ? 1 : 0,
            'updater_blocked_by' => Payload::strings($data['blocked_by'] ?? null),
            'plugins' => self::autoUpdateCoverage($data['plugin_items'] ?? null, $data['plugins'] ?? null),
            'themes' => self::autoUpdateCoverage($data['theme_items'] ?? null, $data['themes'] ?? null),
        ];
    }

    /**
     * `all`, `partial` or `none` from the Engine's `name => enabled|disabled`
     * map. Without a usable map (none installed, or an Engine that does not
     * send one) the Engine's own `on`/`off` decides between `all` and `none`.
     * {@see NewItemAutoUpdates} reads it too.
     *
     * @return 'all'|'partial'|'none'
     */
    public static function autoUpdateCoverage(mixed $items, mixed $aggregate): string
    {
        $statuses = is_array($items) ? array_filter($items, 'is_string') : [];
        if ($statuses === []) {
            return $aggregate === 'on' ? 'all' : 'none';
        }

        $enabled = count(array_filter($statuses, fn (string $status): bool => in_array($status, ['enabled', 'on'], true)));
        if ($enabled === 0) {
            return 'none';
        }

        return $enabled === count($statuses) ? 'all' : 'partial';
    }

    /**
     * Write **only** the fields the CA actually changed, so toggling core
     * auto-updates does not disable plugin/theme auto-updates.
     *
     * @param  array<string, mixed>  $params  CA fields auto_update / auto_update_plugins / auto_update_themes
     */
    public function setAutoUpdate(Application $application, array $params): void
    {
        $api = $this->api($application);
        $current = $api->autoUpdate($application->engineProject());

        $mapped = [];
        if (isset($params['auto_update'])) {
            $core = $this->coreSetting(Payload::int($params['auto_update']) ?? 0);
            if ($core !== ($current['core'] ?? null)) {
                $mapped['core'] = $core;
            }
        }
        if (isset($params['auto_update_plugins'])) {
            $plugins = (Payload::int($params['auto_update_plugins']) ?? 0) === 1 ? 'on' : 'off';
            if ($plugins !== ($current['plugins'] ?? null)) {
                $mapped['plugins'] = $plugins;
            }
        }
        if (isset($params['auto_update_themes'])) {
            $themes = (Payload::int($params['auto_update_themes']) ?? 0) === 1 ? 'on' : 'off';
            if ($themes !== ($current['themes'] ?? null)) {
                $mapped['themes'] = $themes;
            }
        }

        if ($mapped !== []) {
            $api->setAutoUpdate($application->engineProject(), $mapped);
        }
    }

    private function coreSetting(int $value): string
    {
        return $value === 2 ? 'minor' : ($value === 1 ? 'on' : 'off');
    }

    /**
     * `wp plugin list` reads the database: a site whose core cannot be queried
     * (`no_config`, a database that is down) lists nothing, as the maintenance read.
     *
     * `$dropStaleStatuses` false keeps the status rows of plugins WordPress does not list: a check made before a
     * delete must leave the failed install's row the delete clears and answers for. `$withFailedInstalls` adds the
     * rows of recent failed installs ({@see WordPressAsyncStatus::FAILED_INSTALL_SHOWN_SECONDS}).
     *
     * @return list<array<string, mixed>>
     */
    public function plugins(Application $application, bool $dropStaleStatuses = true, bool $withFailedInstalls = false): array
    {
        $api = $this->api($application);
        $plugins = self::listWhenCheckable($api, $application, static fn (): array => $api->plugins($application->engineProject()));
        if ($plugins === null) {
            return [];
        }
        if ($dropStaleStatuses) {
            $this->dropStalePluginStatuses($application, $plugins);
        }

        return $this->plugins->presentList($application, $plugins, $withFailedInstalls);
    }

    /**
     * A plugin status row whose plugin WordPress does not list is deleted unless its
     * operation is still pending or running – those rows stay and the
     * presenter shows them – or it is an install that failed recently, which the list route still shows.
     *
     * @param  list<array<string, mixed>>  $plugins  the Engine list
     */
    private function dropStalePluginStatuses(Application $application, array $plugins): void
    {
        WordPressAsyncStatus::query()
            ->where('application_id', $application->id)
            ->where('type', WordPressAsyncStatus::PLUGIN)
            ->whereNotIn('name', array_map(static fn (array $plugin): string => Payload::string($plugin['name'] ?? ''), $plugins))
            ->whereNotIn('status', [WordPressAsyncStatus::PENDING, WordPressAsyncStatus::IN_PROGRESS])
            ->whereNotIn('name', array_keys(WordPressAsyncStatus::recentFailedInstalls($application->id, WordPressAsyncStatus::PLUGIN)))
            ->delete();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function searchPlugins(Application $application, string $term): array
    {
        $api = $this->api($application);
        if (! self::checkable($api->core($application->engineProject()))) {
            return [];
        }

        $rows = self::withoutSlugs($api->searchPlugins($application->engineProject(), $term), $this->blacklist->pluginsNotToInstall($application));

        return array_map(fn (array $row): array => $this->plugins->presentSearch($row), $rows);
    }

    /**
     * `wp theme list` reads the database: same rule as {@see self::plugins()}.
     *
     * @return list<array<string, mixed>>
     */
    public function themes(Application $application, bool $withFailedInstalls = false): array
    {
        $api = $this->api($application);
        $themes = self::listWhenCheckable($api, $application, static fn (): array => $api->themes($application->engineProject()));

        return $themes === null ? [] : $this->themes->presentList($application, $themes, $withFailedInstalls);
    }

    /**
     * A list that reads the database, asked straight away: one Engine call.
     * Only when the list fails is the core read; a core that cannot be queried
     * (`no_config`, a database that is down) lists nothing (null), and any other
     * failure stands.
     *
     * @param  callable(): list<array<string, mixed>>  $read
     * @return list<array<string, mixed>>|null
     */
    private static function listWhenCheckable(WordPressApi $api, Application $application, callable $read): ?array
    {
        try {
            return $read();
        } catch (EngineValidationException|EngineRequestException $e) {
            $core = $api->core($application->engineProject());
            // WordPress is there but its database is not: an empty list read
            // as "no plugins installed" on a site that answers 500.
            if (self::databaseUnreachable($core)) {
                throw ValidationException::withMessages([EngineText::DATABASE_UNREACHABLE]);
            }
            if (! self::checkable($core)) {
                return null;
            }

            throw $e;
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function searchThemes(Application $application, string $term): array
    {
        $api = $this->api($application);
        if (! self::checkable($api->core($application->engineProject()))) {
            return [];
        }

        $rows = self::withoutSlugs($api->searchThemes($application->engineProject(), $term), $this->blacklist->themesNotToInstall($application));

        return array_map(fn (array $row): array => $this->themes->presentSearch($row), $rows);
    }

    /**
     * The search results less the ones the plan does not let install, as the
     * 1.x panel filtered them.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $slugs
     * @return list<array<string, mixed>>
     */
    private static function withoutSlugs(array $rows, array $slugs): array
    {
        if ($slugs === []) {
            return $rows;
        }

        return array_values(array_filter($rows, static fn (array $row): bool => ! WordPressSlugs::listed(Payload::string($row['slug'] ?? null), $slugs)));
    }

    /**
     * @throws ValidationException the plan forbids the slug
     */
    private static function refuseListed(bool $listed, string $key, string $slug, string $message): void
    {
        if ($listed) {
            throw ValidationException::withMessages([$key => [sprintf($message, $slug)]]);
        }
    }

    /**
     * wordpress.org names are lower case: `wp plugin install Hello-Dolly` installs nothing, and its row would
     * never leave `pending`.
     *
     * @throws ValidationException
     */
    private static function refuseNotLowerCase(string $name): void
    {
        if ($name !== strtolower($name)) {
            throw ValidationException::withMessages(['slug' => [sprintf(self::NOT_LOWER_CASE, $name, strtolower($name))]]);
        }
    }

    /**
     * @throws ValidationException the plan does not let the plugin be activated
     * @throws EngineValidationException|EngineRequestException WP-CLI or the Engine refused the activation
     */
    public function activatePlugin(Application $application, string $plugin): void
    {
        self::refuseListed(WordPressSlugs::pluginListed($plugin, $this->blacklist->pluginsNotToActivate($application)), 'plugin', $plugin, self::PLUGIN_ACTIVATION_REFUSAL);

        $this->api($application)->activatePlugin($application->engineProject(), $plugin);
    }

    public function deactivatePlugin(Application $application, string $plugin): void
    {
        $api = $this->api($application);

        // A plugin missing from WordPress (e.g. a failed install) answers success and
        // drops its stale status row instead of failing in WP-CLI.
        if (! $this->pluginInstalled($api, $application, $plugin)) {
            $this->statuses->forget($application, WordPressAsyncStatus::PLUGIN, $plugin);

            return;
        }

        $api->deactivatePlugin($application->engineProject(), $plugin);
    }

    /**
     * A plugin missing from WordPress is not deleted again, and the plugin's
     * status row goes in both cases. The plugin list decides over a `false`
     * installed check: a plugin WordPress lists is deleted, never only its
     * row.
     *
     * @return string|null the panel's sentence when the plugin's files were deleted but its uninstall did not run
     *                     (a plugin that breaks the site when loaded): its settings, dropins or constants may be left
     *                     behind
     */
    public function deletePlugin(Application $application, string $plugin): ?string
    {
        return $this->whileDeleting($application, WordPressAsyncStatus::PLUGIN, $plugin, fn (): ?string => $this->deletePluginOnce($application, $plugin));
    }

    /**
     * One delete of a plugin or theme at a time: the others would find it still installed, answer success too and each
     * write an Activity Log row for the one that was deleted.
     *
     * @template T
     *
     * @param  callable(): T  $delete
     * @return T
     *
     * @throws EngineRequestException 409
     */
    private function whileDeleting(Application $application, string $type, string $name, callable $delete): mixed
    {
        $lock = Cache::lock(self::DELETE_LOCK.$application->id.':'.$type.':'.sha1($name), self::DELETE_LOCK_SECONDS);
        if (! $lock->get()) {
            throw new EngineRequestException(409, sprintf(self::DELETE_RUNNING, $type, $name));
        }

        try {
            return $delete();
        } finally {
            $lock->release();
        }
    }

    private function deletePluginOnce(Application $application, string $plugin): ?string
    {
        $this->refuseWhileInstalling($application, WordPressAsyncStatus::PLUGIN, $plugin);
        $api = $this->api($application);
        $warning = null;

        if ($this->pluginInstalled($api, $application, $plugin) || $this->pluginListed($api, $application, $plugin)) {
            $warning = $this->deleteInstalledPlugin($api, $application, $plugin);
        } else {
            $this->refuseUnknownPlugin($application, $plugin);
        }

        $this->statuses->forget($application, WordPressAsyncStatus::PLUGIN, $plugin);

        return $warning;
    }

    /**
     * The Engine's `Plugins::deleteWithoutUninstall()` answers "Plugin '<slug>' was deleted, but its uninstall did
     * not run: …".
     *
     * @return string|null the panel's sentence when the uninstall did not run
     */
    private function deleteInstalledPlugin(WordPressApi $api, Application $application, string $plugin): ?string
    {
        $message = Payload::nullableString(Payload::object($api->deletePlugin($application->engineProject(), $plugin)->json('data'))['message'] ?? null);
        $this->deleteLeftoverPlugin($api, $application, $plugin);

        return $message !== null && str_contains($message, 'uninstall did not run') ? self::uninstallWarning($plugin, $message) : null;
    }

    /**
     * A queued or running install would put the plugin or theme (back) in place a moment after the delete, also a
     * forced reinstall of one WordPress has.
     *
     * @throws EngineRequestException 409
     */
    private function refuseWhileInstalling(Application $application, string $type, string $name): void
    {
        if ($this->statuses->installRunning($application, $type, $name)) {
            throw new EngineRequestException(409, "The {$type} '{$name}' is still being installed. Delete it when the install has finished.");
        }
    }

    /**
     * A plugin neither in WordPress nor with a row of a failed install to clear: 404, as an update of it answers.
     *
     * @throws EngineRequestException 404
     */
    private function refuseUnknownPlugin(Application $application, string $plugin): void
    {
        if (! $this->statuses->exists($application, WordPressAsyncStatus::PLUGIN, $plugin)) {
            throw new EngineRequestException(404, "The plugin '{$plugin}' is not installed.");
        }
    }

    /**
     * The Engine appends WP-CLI's failure to its sentence. When a plugin breaks the site on load that failure is a PHP
     * fatal with its whole stack trace (the wp-cli phar's paths, the account's home path), which the path redaction
     * does not cover: the customer gets the friendly sentence for it, or the plain internal-error one for any other
     * text that names internals or spans lines, and the full text stays in the log.
     */
    private static function uninstallWarning(string $plugin, string $message): string
    {
        $reason = trim((string) preg_replace('/^.*?uninstall did not run:\s*/s', '', $message, 1));
        $friendly = EngineText::friendly($reason);
        if ($friendly === null && ($reason === '' || EngineText::leaksInternals($reason) || str_contains($reason, 'phar://') || str_contains($reason, "\n"))) {
            $friendly = EngineText::INTERNAL_ERROR_DETAIL;
        }
        if ($friendly !== null) {
            Log::warning('Engine text hidden from the Client Area.', ['message' => $message]);
        }

        return sprintf(self::UNINSTALL_DID_NOT_RUN, $plugin, $friendly ?? $reason);
    }

    /**
     * Whether WordPress has the plugin (`GET wp/plugins/{p}/installed`). Only
     * an explicit `installed: false` means missing; any other answer keeps
     * the WP-CLI call (the Engine answer is untrusted).
     */
    private function pluginInstalled(WordPressApi $api, Application $application, string $plugin): bool
    {
        return ($api->pluginInstalled($application->engineProject(), $plugin)['installed'] ?? null) !== false;
    }

    /**
     * `wp plugin uninstall` answers success and leaves the files when the plugin's own uninstall.php exits, as many
     * do when they are not run from wp-admin's Delete (Disable Blog: `check_ajax_referer()`), and the Engine's delete
     * passes that success on. A plugin WordPress still lists after it is deleted without its
     * uninstall and without loading any plugin, as the Engine deletes one whose uninstall fails. What WP-CLI answers
     * is not trusted: the controller reads the list again and says so when the plugin is still there.
     */
    private function deleteLeftoverPlugin(WordPressApi $api, Application $application, string $plugin): void
    {
        if (! $this->pluginListed($api, $application, $plugin)) {
            return;
        }

        try {
            $api->command($application->engineProject(), ['plugin', 'delete', $plugin, '--skip-plugins', '--skip-themes']);
        } catch (EngineException|EngineValidationException $e) {
            Log::warning('The leftover plugin could not be deleted.', ['application' => $application->id, 'plugin' => $plugin, 'message' => $e->getMessage()]);
        }
    }

    /**
     * Whether WordPress lists the plugin (`GET wp/plugins`). A list the Engine
     * cannot give counts as not listed, so the installed check alone decides,
     * as before.
     */
    private function pluginListed(WordPressApi $api, Application $application, string $plugin): bool
    {
        try {
            $rows = $api->plugins($application->engineProject());
        } catch (EngineException|EngineValidationException) {
            return false;
        }

        return self::lists($rows, $plugin);
    }

    /**
     * Whether a plugin list (the Engine's rows or the presented ones) has a row named `$plugin`.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    public static function lists(array $rows, string $plugin): bool
    {
        foreach ($rows as $row) {
            if (($row['name'] ?? null) === $plugin) {
                return true;
            }
        }

        return false;
    }

    public function activateTheme(Application $application, string $theme): void
    {
        $this->api($application)->activateTheme($application->engineProject(), $theme);
    }

    public function deleteTheme(Application $application, string $theme): void
    {
        $this->whileDeleting($application, WordPressAsyncStatus::THEME, $theme, fn () => $this->deleteThemeOnce($application, $theme));
    }

    private function deleteThemeOnce(Application $application, string $theme): void
    {
        $this->refuseWhileInstalling($application, WordPressAsyncStatus::THEME, $theme);
        $api = $this->api($application);
        $themes = $this->installedThemes($api, $application);

        if ($themes !== null) {
            $this->refuseUndeletableTheme($application, $themes, $theme);
        }

        if ($themes === null || array_key_exists($theme, $themes)) {
            $api->deleteTheme($application->engineProject(), $theme);
        }
        $this->statuses->forget($application, WordPressAsyncStatus::THEME, $theme);
    }

    /**
     * WP-CLI never deletes the active theme, and answers success for a theme it does not have, so a theme
     * WordPress does not list is never sent to it. Its failed or stale install row is cleared, as a plugin's is;
     * with no row at all there is nothing to delete.
     *
     * @param  array<string, string>  $themes  name => status
     *
     * @throws ValidationException|EngineRequestException 404 when there is nothing to clear
     */
    private function refuseUndeletableTheme(Application $application, array $themes, string $theme): void
    {
        if (($themes[$theme] ?? null) === 'active') {
            throw ValidationException::withMessages(['theme' => [self::ACTIVE_THEME_REFUSAL]]);
        }

        if (! array_key_exists($theme, $themes) && ! $this->statuses->exists($application, WordPressAsyncStatus::THEME, $theme)) {
            throw new EngineRequestException(404, "The theme '{$theme}' is not installed.");
        }
    }

    /**
     * The installed themes from `wp theme list`, name => status; null when the list cannot be read, so the Engine
     * answers the delete itself.
     *
     * @return array<string, string>|null
     */
    private function installedThemes(WordPressApi $api, Application $application): ?array
    {
        try {
            if (! self::checkable($api->core($application->engineProject()))) {
                return null;
            }

            $themes = [];
            foreach ($api->themes($application->engineProject()) as $row) {
                $name = Payload::string($row['name'] ?? null);
                if ($name !== '') {
                    $themes[$name] = Payload::string($row['status'] ?? null);
                }
            }

            return $themes;
        } catch (EngineRequestException|EngineValidationException) {
            return null;
        }
    }

    /**
     * Install a plugin/theme from a slug or a zip URL – queued, because the CA
     * shows a spinner and waits for a notification. One the plan forbids is
     * refused before it is queued, with the 1.x message.
     *
     * @param  array<string, mixed>  $params  {slug} or {url}
     *
     * @throws ValidationException the plan does not let the plugin be installed
     * @throws EngineRequestException 409 while the plugin's install or update is queued or running, or the project is busy
     */
    public function installPlugin(Application $application, array $params): void
    {
        // A demo panel queues no WordPress change ({@see DemoMode}).
        DemoMode::refuse();
        $name = Payload::string($params['slug'] ?? $params['url'] ?? null);
        self::refuseListed(WordPressSlugs::listed($name, $this->blacklist->pluginsNotToInstall($application)), 'plugin', $name, self::PLUGIN_INSTALL_REFUSAL);
        self::refuseNotLowerCase($name);
        $this->refusePresent($application, WordPressAsyncStatus::PLUGIN, $name, $params);
        $this->claimWhileIdle($application, WordPressAsyncStatus::PLUGIN, $name, 'install');

        RunWordPressActionJob::dispatch(
            $application->id,
            RunWordPressActionJob::PLUGIN_INSTALL,
            'user.instance.plugin.install_finished',
            'user.instance.plugin.install_failed',
            $params,
            WordPressAsyncStatus::PLUGIN,
            $name,
            'install',
        );
    }

    /**
     * @param  array<string, mixed>  $params
     *
     * @throws ValidationException the plan does not let the theme be installed
     * @throws EngineRequestException 409 while the theme's install or update is queued or running, or the project is busy
     */
    public function installTheme(Application $application, array $params): void
    {
        // A demo panel queues no WordPress change ({@see DemoMode}).
        DemoMode::refuse();
        $name = Payload::string($params['slug'] ?? $params['url'] ?? null);
        self::refuseListed(WordPressSlugs::listed($name, $this->blacklist->themesNotToInstall($application)), 'theme', $name, self::THEME_INSTALL_REFUSAL);
        self::refuseNotLowerCase($name);
        $this->refusePresent($application, WordPressAsyncStatus::THEME, $name, $params);
        $this->claimWhileIdle($application, WordPressAsyncStatus::THEME, $name, 'install');

        RunWordPressActionJob::dispatch(
            $application->id,
            RunWordPressActionJob::THEME_INSTALL,
            'user.instance.theme.install_finished',
            'user.instance.theme.install_failed',
            $params,
            WordPressAsyncStatus::THEME,
            $name,
            'install',
        );
    }

    public function updatePlugin(Application $application, string $plugin): void
    {
        // A demo panel queues no WordPress change ({@see DemoMode}).
        DemoMode::refuse();
        $this->refuseMissing($application, WordPressAsyncStatus::PLUGIN, $plugin);
        $this->claimWhileIdle($application, WordPressAsyncStatus::PLUGIN, $plugin, 'update');

        // The notification's plugin row is built by the job from the Engine's
        // final state, never merged into the dispatch payload.
        RunWordPressActionJob::dispatch(
            $application->id,
            RunWordPressActionJob::PLUGIN_UPDATE,
            'user.instance.plugin.update_finished',
            'user.instance.plugin.update_failed',
            [],
            WordPressAsyncStatus::PLUGIN,
            $plugin,
            'update',
        );
    }

    public function updateTheme(Application $application, string $theme): void
    {
        // A demo panel queues no WordPress change ({@see DemoMode}).
        DemoMode::refuse();
        $this->refuseMissing($application, WordPressAsyncStatus::THEME, $theme);
        $this->claimWhileIdle($application, WordPressAsyncStatus::THEME, $theme, 'update');

        RunWordPressActionJob::dispatch(
            $application->id,
            RunWordPressActionJob::THEME_UPDATE,
            'user.instance.theme.update_finished',
            'user.instance.theme.update_failed',
            [],
            WordPressAsyncStatus::THEME,
            $theme,
            'update',
        );
    }

    /**
     * Marks the action pending for its job, unless the project is busy with work the job would fail beside or the
     * item's action already runs.
     *
     * @return array{action: string, status: string, message: string|null}|null the item's row before, for {@see WordPressAsyncStatuses::restore()}
     *
     * @throws EngineRequestException 409
     */
    private function claimWhileIdle(Application $application, string $type, string $name, string $action): ?array
    {
        return $this->backups->whileNoneStarts($application, function () use ($application, $type, $name, $action): ?array {
            $this->busy->refuseWhileBusy($application);

            return $this->statuses->claim($application, $type, $name, $action);
        });
    }

    /**
     * An update of a plugin or theme WordPress does not have is refused at once, not in the e-mail that follows.
     * Only an explicit `installed: false` refuses: an Engine that cannot answer leaves the update to the queue.
     *
     * @throws EngineRequestException 404 when WordPress does not have it
     */
    private function refuseMissing(Application $application, string $type, string $name): void
    {
        $api = $this->api($application);

        try {
            $installed = $type === WordPressAsyncStatus::THEME
                ? $api->themeInstalled($application->engineProject(), $name)
                : $api->pluginInstalled($application->engineProject(), $name);
        } catch (EngineException) {
            return;
        }

        if (($installed['installed'] ?? null) === false) {
            throw new EngineRequestException(404, "The {$type} '{$name}' is not installed.");
        }
    }

    /**
     * `wp plugin install <slug>` without `--force` leaves a present copy as it is, so a queued install would only
     * show the item as pending until the job ends. Only an explicit `installed: true` refuses, and a forced or
     * activating install still runs; an Engine that cannot answer leaves the install to the queue.
     *
     * @param  array<string, mixed>  $params
     *
     * @throws EngineRequestException 409 when WordPress has it
     */
    private function refusePresent(Application $application, string $type, string $name, array $params): void
    {
        if (! empty($params['force']) || ! empty($params['activate'])) {
            return;
        }

        $api = $this->api($application);

        try {
            $installed = $type === WordPressAsyncStatus::THEME
                ? $api->themeInstalled($application->engineProject(), $name)
                : $api->pluginInstalled($application->engineProject(), $name);
        } catch (EngineException) {
            return;
        }

        if (($installed['installed'] ?? null) === true) {
            throw new EngineRequestException(409, "The {$type} '{$name}' is already installed.");
        }
    }

    /**
     * Core update to a given version – queued, once at a time. On a project that
     * is still being installed or is busy it would fail a moment later, and a
     * client told it was accepted would get its "failed" notification.
     *
     * @param  array<string, mixed>  $params
     *
     * @throws ValidationException 409 while the project is being installed
     * @throws EngineRequestException 409 while the project is busy or another core update is queued or running
     */
    public function updateCore(Application $application, array $params): void
    {
        // A demo panel queues no WordPress change ({@see DemoMode}).
        DemoMode::refuse();
        app(DeployState::class)->refuseWhileInstalling($application, 'version');
        $version = $this->resolveLatest($application, Payload::nullableString($params['version'] ?? null));
        $this->refuseOlderThanInstalled($application, $version);

        // The CA gates its "updating" spinner on async_status.update
        // (Instances.js:246). The Engine has no such key, so the panel owns it.
        $before = $this->claimWhileIdle($application, WordPressAsyncStatus::CORE, WordPressAsyncStatus::CORE, 'update');

        // The dialog's backup box (docs "Updating WordPress"): the backup is
        // started here and the job waits for its task, so the update runs on a
        // copy it can be rolled back to. A project with no backup container is
        // refused before anything is queued.
        try {
            $backupTask = ($params['create_backup'] ?? false) === true
                ? $this->backupBeforeUpdate($application, $version)
                : null;
        } catch (\Throwable $e) {
            $this->statuses->restore($application, WordPressAsyncStatus::CORE, WordPressAsyncStatus::CORE, $before);

            throw $e;
        }

        RunWordPressActionJob::dispatch(
            $application->id,
            RunWordPressActionJob::CORE_UPDATE,
            'user.instance.update_wordpress_finished',
            'user.instance.update_wordpress_failed',
            array_filter(['version' => $version], static fn ($v) => $v !== null && $v !== ''),
            WordPressAsyncStatus::CORE,
            WordPressAsyncStatus::CORE,
            'update',
            $backupTask,
        );
    }

    /**
     * `latest` is the newest release the site itself is offered (the list the update dialog shows). The Engine's
     * bare `wp core update` changes nothing on a current site, so a site with no newer release is refused; one whose
     * offers cannot be read passes `latest` on.
     */
    private function resolveLatest(Application $application, ?string $version): ?string
    {
        if ($version !== 'latest') {
            return $version;
        }

        try {
            $api = $this->api($application);
            $core = $api->core($application->engineProject());
            if (! self::checkable($core)) {
                return $version;
            }
            $installed = Payload::nullableString($core['version'] ?? null) ?? '';
            $offered = [];
            foreach (Payload::objects($api->coreUpdates($application->engineProject())) as $update) {
                $offer = Payload::nullableString($update['version'] ?? null);
                if ($offer !== null && preg_match('/^\d+\.\d+(\.\d+)?$/', $offer) === 1) {
                    $offered[] = $offer;
                }
            }
        } catch (\Throwable $e) {
            report($e);

            return $version;
        }

        if ($offered === []) {
            throw ValidationException::withMessages(['version' => [sprintf(self::CORE_UP_TO_DATE, $installed)]]);
        }
        usort($offered, static fn (string $a, string $b): int => version_compare($a, $b));

        return $offered[count($offered) - 1];
    }

    /**
     * The Engine refuses a core update to a release older than the installed one (WordPress migrates its database
     * up only; Engine `Core::refuseOlderThanInstalled`). It is refused here before anything is queued, so the user
     * sees it, as is an update to the release already installed. A site whose version cannot be read refuses
     * nothing: the Engine still refuses a downgrade.
     */
    private function refuseOlderThanInstalled(Application $application, ?string $version): void
    {
        if ($version === null || preg_match('/^\d+\.\d+(\.\d+)?$/', $version) !== 1) {
            return;
        }

        try {
            $installed = Payload::nullableString($this->api($application)->core($application->engineProject())['version'] ?? null);
        } catch (\Throwable $e) {
            report($e);

            return;
        }

        if ($installed === null || preg_match('/^\d+(\.\d+)*$/', $installed) !== 1) {
            return;
        }
        $compared = version_compare(self::release($installed), self::release($version));
        if ($compared > 0) {
            throw ValidationException::withMessages(['version' => [sprintf(self::CORE_DOWNGRADE_REFUSAL, $installed, $version)]]);
        }
        // WP-CLI answers "up to date" and installs nothing.
        if ($compared === 0) {
            throw ValidationException::withMessages(['version' => [sprintf(self::CORE_ALREADY_INSTALLED, $installed)]]);
        }
    }

    /** wordpress.org serves 6.7 for 6.7.0, so both name one release. */
    private static function release(string $version): string
    {
        return substr_count($version, '.') > 1 && str_ends_with($version, '.0') ? substr($version, 0, -2) : $version;
    }

    /**
     * The backup the update's checkbox asks for: files and databases, noted with
     * the version, so the Backups tab says what it was made for.
     *
     * @return int|null the Engine task that writes it
     */
    private function backupBeforeUpdate(Application $application, ?string $version): ?int
    {
        $note = $version === null || $version === ''
            ? 'Before the WordPress update'
            : "Before the WordPress update to {$version}";

        $backup = $this->backups->start($application, true, true, $note, forCoreUpdate: true);

        return Payload::int(Payload::object($backup['async_status'] ?? null)['task_id'] ?? null);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function config(Application $application): array
    {
        $rows = $this->api($application)->config($application->engineProject());

        // A secret constant keeps its row and its type; only its value is
        // replaced, so the CA can offer the reveal instead of the value.
        return array_map(static function (array $row): array {
            if (! ProjectSecrets::isSecret(Payload::nullableString($row['name'] ?? null))) {
                return $row;
            }

            $row['value'] = ProjectSecrets::MASK;
            $row['secret'] = true;

            return $row;
        }, Payload::objects($rows));
    }

    public const string CONFIG_WRITE_LOCK = 'client-area:wp-config:';

    /** Longer than the change that makes the most Engine calls (a Debug Mode switch) takes when each answers slowly. */
    private const int CONFIG_WRITE_LOCK_SECONDS = 180;

    /** How long a change waits for the one before it, within the request's time. */
    private const int CONFIG_WRITE_WAIT_SECONDS = 30;

    public const string CONFIG_WRITE_BUSY = 'Another change of this project\'s wp-config.php is still being saved. Try again in a moment.';

    /**
     * The existence check and the write run as one per project, so of parallel adds of a name the later ones
     * see the first and are refused instead of replacing its value.
     *
     * @param  array<string, mixed>  $params
     */
    public function createConfig(Application $application, array $params): void
    {
        $this->whileWritingConfig($application, fn () => $this->addConfig($application, $params));
    }

    /**
     * WP-CLI rewrites the whole wp-config.php, so two changes at once lose one of them or find the file half written.
     *
     * @param  callable(): void  $change
     */
    private function whileWritingConfig(Application $application, callable $change): void
    {
        try {
            Cache::lock(self::CONFIG_WRITE_LOCK.$application->id, self::CONFIG_WRITE_LOCK_SECONDS)
                ->block(self::CONFIG_WRITE_WAIT_SECONDS, $change);
        } catch (LockTimeoutException) {
            abort(409, self::CONFIG_WRITE_BUSY);
        }
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function addConfig(Application $application, array $params): void
    {
        // Adding a constant is a PUT of one constant, never Engine `POST
        // wp/config` (which *creates* wp-config.php).
        $name = Payload::string($params['name'] ?? $params['constant'] ?? null);

        // That PUT also replaces an entry of the name (an "add" of DB_NAME would rewrite the site's database).
        // Changing an entry is the edit route's job.
        if ($this->configTypes($application, $name) !== []) {
            throw ValidationException::withMessages(['name' => [sprintf(self::CONFIG_EXISTS_REFUSAL, $name)]]);
        }

        try {
            $this->api($application)->setConfig($application->engineProject(), $name, array_filter([
                'value' => $params['value'] ?? '',
                'type' => $params['type'] ?? null,
            ], static fn ($v) => $v !== null));
        } catch (EngineRequestException $e) {
            throw $this->configNameRefusal($e);
        }
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function setConfig(Application $application, string $constant, array $params): void
    {
        $this->whileWritingConfig($application, fn () => $this->changeConfig($application, $constant, $params));
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function changeConfig(Application $application, string $constant, array $params): void
    {
        // WP-CLI adds a second entry instead of converting one of the other type, which WordPress would never read
        // (a `$WP_DEBUG` beside the `WP_DEBUG` constant in effect).
        $type = Payload::nullableString($params['type'] ?? null);
        $types = $this->configTypes($application, $constant);
        if ($type !== null && $types !== [] && ! in_array($type, $types, true)) {
            throw ValidationException::withMessages(['type' => [sprintf(self::CONFIG_TYPE_REFUSAL, $constant, $types[0])]]);
        }
        $this->refuseUnknownDatabaseLogin($application, $constant, $params);

        try {
            $this->api($application)->setConfig($application->engineProject(), $constant, $params);
        } catch (EngineRequestException $e) {
            throw $this->configNameRefusal($e);
        }
    }

    public function deleteConfig(Application $application, string $constant, ?string $type = null): void
    {
        try {
            $this->whileWritingConfig($application, function () use ($application, $constant, $type): void {
                $this->api($application)->deleteConfig($application->engineProject(), $constant, $type);
            });
        } catch (EngineRequestException $e) {
            throw $this->configNameRefusal($e);
        }
    }

    /**
     * The types (`constant`, `variable`) wp-config.php has an entry of the name in.
     *
     * @return list<string>
     */
    private function configTypes(Application $application, string $name): array
    {
        $types = [];
        foreach (Payload::objects($this->api($application)->config($application->engineProject())) as $row) {
            if (Payload::nullableString($row['name'] ?? null) === $name) {
                $types[] = Payload::string($row['type'] ?? null);
            }
        }

        return array_values(array_unique($types));
    }

    public const CONFIG_DATABASE_REFUSAL = "This project has no MySQL database named '%s', so WordPress could not connect to it.";

    public const CONFIG_DATABASE_USER_REFUSAL = "This project has no MySQL user named '%s', so WordPress could not connect as it.";

    /**
     * A DB_NAME or DB_USER that names no database or user of the account takes
     * the site down. The unchanged value passes, and so does any value when the
     * server cannot list them.
     *
     * @param  array<string, mixed>  $params
     */
    private function refuseUnknownDatabaseLogin(Application $application, string $constant, array $params): void
    {
        if (! in_array($constant, ['DB_NAME', 'DB_USER'], true) || Payload::nullableString($params['type'] ?? null) === 'variable') {
            return;
        }

        $value = Payload::string($params['value'] ?? null);
        if ($value === WordPressConstants::get($application, $constant)) {
            return;
        }

        $mysql = new MysqlApi($application->engine());
        try {
            $names = $constant === 'DB_NAME'
                ? array_map(static fn (array $row): string => Payload::string($row['database'] ?? null), $mysql->databases($application->engineProject()))
                : array_map(static fn (array $row): string => Payload::string($row['user'] ?? null), $mysql->users($application->engineProject()));
        } catch (EngineRequestException|EngineValidationException) {
            return;
        }

        if (! in_array($value, $names, true)) {
            $message = $constant === 'DB_NAME' ? self::CONFIG_DATABASE_REFUSAL : self::CONFIG_DATABASE_USER_REFUSAL;

            throw ValidationException::withMessages(['value' => [sprintf($message, $value)]]);
        }
    }

    /**
     * A name the Engine's `wp/config/{name}` route does not carry comes back as
     * a routing 405, which the CA shows on the name field, never as its text.
     * Every other Engine error stays as it is.
     */
    private function configNameRefusal(EngineRequestException $e): EngineRequestException|ValidationException
    {
        return $e->engineStatus === 405
            ? ValidationException::withMessages(['name' => [PhpIdentifier::REFUSAL]])
            : $e;
    }

    /**
     * @return list<array<string, mixed>>
     */
    /**
     * WP-CLI returns `ID`; the CA reads `id`.
     *
     * @return list<array<string, mixed>>
     */
    public function users(Application $application, ?string $role = null, ?int $onlyUserId = null): array
    {
        $rows = $this->api($application)->users($application->engineProject(), $role);
        if ($onlyUserId !== null) {
            $rows = array_values(array_filter(
                $rows,
                static fn (array $row): bool => Payload::int($row['ID'] ?? $row['id'] ?? null) === $onlyUserId,
            ));
        }

        // The 1.x user resource shape.
        return array_map(static fn (array $row): array => [
            'id' => $row['ID'] ?? $row['id'] ?? null,
            'username' => $row['user_login'] ?? $row['login'] ?? null,
            'display_name' => $row['display_name'] ?? null,
            'email' => $row['user_email'] ?? $row['email'] ?? null,
            'role' => $row['roles'] ?? $row['role'] ?? [],
            'user_registered' => $row['user_registered'] ?? null,
        ], $rows);
    }

    /**
     * @param  array<string, mixed>  $params  CA field `username` (+ display_name, role, for_sso)
     */
    public function createUser(Application $application, array $params): void
    {
        try {
            $this->api($application)->createUser($application->engineProject(), array_filter([
                'login' => $params['username'] ?? $params['login'] ?? null,
                'email' => $params['email'] ?? null,
                'password' => $params['password'] ?? null,
                'role' => $params['role'] ?? null,
                'display_name' => $params['display_name'] ?? null,
                'send_email' => $params['send_email'] ?? null,
            ], static fn ($v) => $v !== null));
        } catch (EngineValidationException $e) {
            throw self::loginAsUsername($e);
        }
    }

    /**
     * The Engine names the new user's login `login`; the Client Area form,
     * the REST body and the MCP tool name it `username`. Its field error is
     * keyed and worded `username`, so it lands on the field that was sent.
     * Every other field error stays as it is.
     */
    private static function loginAsUsername(EngineValidationException $e): EngineValidationException
    {
        if (! array_key_exists('login', $e->errors)) {
            return $e;
        }

        $word = static fn (mixed $text): mixed => is_string($text) ? (preg_replace('/\bThe login\b/', 'The username', $text) ?? $text) : $text;
        $errors = [];
        foreach ($e->errors as $field => $messages) {
            if ($field === 'login') {
                $errors['username'] = array_map($word, $messages);
            } else {
                $errors[$field] = $messages;
            }
        }
        $problems = array_map(
            static fn (array $problem): array => ($problem['field'] ?? null) === 'login' ? ['field' => 'username'] + $problem : $problem,
            $e->problems,
        );

        return new EngineValidationException(Payload::string($word($e->getMessage())), $errors, $problems, $e->response);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function updateUser(Application $application, string $user, array $params): void
    {
        $this->refuseLoginRename($application, $user, Payload::nullableString($params['username'] ?? null));

        // The CA's edit form leaves the password null to keep the current one;
        // null is never sent.
        $this->api($application)->updateUser($application->engineProject(), $user, array_filter([
            'email' => $params['email'] ?? null,
            'display_name' => $params['display_name'] ?? null,
            'role' => $params['role'] ?? null,
            'password' => $params['password'] ?? null,
        ], static fn ($v) => $v !== null));
    }

    /** WordPress cannot rename a login and the Engine has no field for it, so a new one is refused, not dropped. */
    private function refuseLoginRename(Application $application, string $user, ?string $username): void
    {
        $login = $username === null ? null : $this->userLogin($application, $user);
        if ($login !== null && $username !== $login) {
            throw ValidationException::withMessages(['username' => [self::USERNAME_FIXED]]);
        }
    }

    /** The user's login, or null when the Engine does not list the user (its update then answers). */
    private function userLogin(Application $application, string $user): ?string
    {
        foreach ($this->api($application)->users($application->engineProject()) as $row) {
            if ((string) Payload::int($row['ID'] ?? $row['id'] ?? null) === $user) {
                return Payload::nullableString($row['user_login'] ?? $row['login'] ?? null);
            }
        }

        return null;
    }

    public function deleteUser(Application $application, string $user): void
    {
        $this->api($application)->deleteUser($application->engineProject(), $user);
    }

    /**
     * Reset a WordPress user's password. The panel generates one and returns it,
     * as the CA expects (the Engine needs a password rather than minting one).
     *
     * @return string the generated password
     */
    public function resetUserPassword(Application $application, string $user): string
    {
        $password = $this->generatePassword();

        $this->api($application)->setUserPassword($application->engineProject(), $user, $password);

        return $password;
    }

    /**
     * @return array<string, mixed>
     */
    public function userSsoUrl(Application $application, string $user): array
    {
        return $this->api($application)->userSso($application->engineProject(), $user);
    }

    /**
     * Renames a project of any type. A WordPress project (stored `type`
     * column) sets the WordPress `blogname` first, then writes `site_name` and
     * `name`. Any other project (`custom` or not detected yet) changes only
     * the panel `name`: no Engine call, `site_name` untouched. A project the
     * panel is installing WordPress on is `custom` until the install ends, and
     * refused as a WordPress one.
     */
    public function setSiteName(Application $application, string $name): void
    {
        $deployState = app(DeployState::class);
        if ($application->type !== Application::TYPE_WORDPRESS && ! $deployState->panelInstallRunning($application)) {
            $application->update(['name' => $name]);

            return;
        }

        $deployState->refuseWhileInstalling($application, 'name');
        $this->api($application)->setOption($application->engineProject(), 'blogname', ['value' => $name]);

        // Panel-owned: the sync never overwrites `site_name`.
        $application->update(['site_name' => $name, 'name' => $name]);
    }

    public function clearCache(Application $application): void
    {
        $this->api($application)->flushCache($application->engineProject());
    }

    /**
     * @return array<string, mixed>
     */
    public function installationDetails(Application $application): array
    {
        $api = $this->api($application);

        $core = $api->core($application->engineProject());
        // One `GET wp/config` list – the debug flag is read from
        // the same answer, never a second request.
        $config = self::hasInstall($core) ? $this->configMap($application) : [];
        $installedIn = Payload::string($application->wordpressDirectory() ?? '');
        $directory = $this->domainDocumentRoot($application);

        return [
            'domain' => $application->domain,
            'url' => $application->siteUrl(),
            'version' => $core['version'] ?? null,
            // Panel-owned site name wins.
            'site_name' => $application->site_name ?? (self::checkable($core) ? $this->siteTitle($api, $application) : null),
            // The document root is the main domain's detail, not a project one;
            // a subdirectory install sits below it.
            'directory' => $installedIn === '' || $directory === null
                ? $directory
                : rtrim($directory, '/').'/'.$installedIn,
            'database_name' => $config['DB_NAME'] ?? null,
            'database_user' => isset($config['DB_USER']) ? ProjectSecrets::MASK : null,
            'database_password' => isset($config['DB_PASSWORD']) ? ProjectSecrets::MASK : null,
            'database_host' => $config['DB_HOST'] ?? null,
            'redis_host' => null,
            'redis_port' => null,
            'redis_password' => null,
            'debug' => $this->enabled($config['WP_DEBUG'] ?? null) ? 'On' : 'Off',
            // A site made from a template: the WordPress login the Engine gave
            // the customer's administrator (an existing template user's when
            // the e-mail or the login matched one), and why it could not.
            'admin_login' => Payload::nullableString($application->wordpressInstall?->params['admin_login'] ?? null),
            'admin_login_error' => Payload::nullableString($application->wordpressInstall?->params['admin_error'] ?? null),
        ];
    }

    /**
     * The project's main domain document root (`GET domains/{domain}`), or null
     * when the Engine does not report the domain.
     */
    private function domainDocumentRoot(Application $application): ?string
    {
        $domain = (string) $application->domain;
        if ($domain === '') {
            return null;
        }

        try {
            foreach ((new DomainsApi($application->engine()))->domains($application->engineProject()) as $candidate) {
                if (($candidate['domain'] ?? null) !== $domain) {
                    continue;
                }

                $details = Payload::object($candidate['details'] ?? null);

                return Payload::nullableString($details['document_root'] ?? null);
            }
        } catch (EngineValidationException) {
            // A control panel lists no domains.
        } catch (EngineException $e) {
            // A read-only detail; the rest of the page is still useful.
            report($e);
        }

        return null;
    }

    /**
     * A random password that satisfies the WordPress password policy.
     */
    private function generatePassword(): string
    {
        return \Illuminate\Support\Str::password(20);
    }

    private function siteTitle(WordPressApi $api, Application $application): mixed
    {
        /** @var mixed $title */
        $title = $this->optionValue($api, $application, 'blogname');

        return is_string($title) ? WordPressSiteName::readable($title) : $title;
    }

    /**
     * @return mixed
     */
    private function optionValue(WordPressApi $api, Application $application, string $option): mixed
    {
        $value = Payload::arrayOrString($api->option($application->engineProject(), $option));

        return is_array($value) ? ($value['value'] ?? null) : $value;
    }
}
