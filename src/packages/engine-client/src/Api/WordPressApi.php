<?php

namespace PanelAlpha\EngineClient\Api;

use Illuminate\Http\Client\Response;
use PanelAlpha\EngineClient\EngineClient;
use PanelAlpha\EngineClient\EngineFeatures;
use PanelAlpha\EngineClient\EngineProject;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;
use PanelAlpha\EngineClient\Support\Payload;

/**
 * Engine WordPress endpoints for one project. Thin and stateless; all Engine
 * paths for this area live here.
 *
 * Most `wp/*` calls are synchronous (one WP-CLI run), but the CA treats plugin/
 * theme/core install & update as async → the service queues them.
 */
final class WordPressApi
{
    /**
     * The wordpress.org plugin fields the CA reads on a search row
     * (`NewPluginCard.vue:16,34,52,58,84` and the install action
     * `PluginsActionsMixin.js:38`): slug, name, rating, active_installs, tested,
     * version, short_description/description, as the 1.x panel asked for; the
     * Engine's default (`name,slug,rating`) would drop the rest.
     */
    private const PLUGIN_SEARCH_FIELDS = 'name,version,slug,rating,last_updated,requires,tested,active_installs,short_description,description,icons';

    /**
     * The wordpress.org theme fields the CA reads on a search row
     * (`NewThemeCard.vue:67,75,79,94,109,126-128`): slug, name, description,
     * rating, preview_url/screenshot_url, version, as the 1.x panel asked for.
     */
    private const THEME_SEARCH_FIELDS = 'name,version,slug,rating,screenshot_url,preview_url,description';

    /**
     * The installed plugin/theme fields the CA reads on a list row: the
     * Engine's default (`name,status,update,version,update_version,auto_update`,
     * `WpPluginController::index`) has no `title` or `description`, which the
     * 1.x panel listed. Engine `fields` (`WpPluginListRequest`,
     * `WpThemeListRequest`) passes them to `wp plugin|theme list --fields`.
     */
    public const LIST_FIELDS = 'name,title,status,update,version,update_version,auto_update,description';

    /**
     * The most slugs one `plugin_items` / `theme_items` map may name (Engine
     * `WpAutoUpdateSetRequest::MAX_ITEMS`).
     */
    private const AUTO_UPDATE_ITEMS_PER_CALL = 100;

    /**
     * A theme WordPress found one folder deeper than usual (a ZIP that
     * unpacks to `mytheme/mytheme/style.css`) and names `<folder>/<folder>`.
     * The Engine's theme routes take one path segment (`WpCliArgument::SLUG`),
     * so such a theme goes to WP-CLI on `POST wp/command`; each part is a slug,
     * which WP-CLI never reads as an option.
     */
    public const string NESTED_THEME = '[A-Za-z0-9_][A-Za-z0-9_.-]*/[A-Za-z0-9_][A-Za-z0-9_.-]*';

    /**
     * `$path` is the install's directory in the project home, when the panel
     * knows it: the Engine's `wp/*` endpoints read the main domain's document
     * root otherwise, so a WordPress installed into a subdirectory would not be
     * found there. `null` keeps every call on the default document root.
     */
    public function __construct(EngineClient $engine, ?string $path = null)
    {
        $this->engine = $path === null || $path === '' ? $engine : $engine->withQuery(['path' => $path]);
    }

    private readonly EngineClient $engine;

    /**
     * Core status: `{installed: bool, version: string|null}`
     * (Engine: core/routes/api.php:296 → WpCoreController::status; a fatal
     * site-load is a 422, "no install" is a 200 with installed=false).
     *
     * `$skipPlugins` runs WP-CLI with --skip-plugins --skip-themes so a broken
     * plugin does not turn a real install into a failure.
     *
     * @return array<string, mixed>
     */
    public function core(EngineProject $project, bool $skipPlugins = true): array
    {
        $query = $skipPlugins ? ['skip_plugins' => 1] : [];

        return Payload::object($this->engine->get($project->enginePath('wp/core'), $query)->json('data'));
    }

    /**
     * `POST wp/search-replace` – `wp search-replace {search} {replacement}` plus
     * optional extra WP-CLI args. Engine `core/routes/api.php:318` →
     * `WpSearchReplaceController::run` / `WpSearchReplaceRequest`; envelope
     * `{data:{search,replacement,message}}`; a non-zero WP-CLI exit is a 422.
     * A dedicated endpoint, never the generic `wp/command`.
     *
     * @param  list<string>  $args
     * @return array<string, mixed>
     */
    public function searchReplace(EngineProject $project, string $search, string $replacement, array $args = []): array
    {
        return Payload::object($this->engine->post($project->enginePath('wp/search-replace'), array_filter([
            'search' => $search,
            'replacement' => $replacement,
            'args' => $args,
        ], static fn (mixed $value): bool => $value !== []))->json('data'));
    }

    /**
     * @return array<string, mixed>
     */
    public function coreUpdates(EngineProject $project): array
    {
        return Payload::object($this->engine->get($project->enginePath('wp/core/updates'), ['skip_plugins' => 1])->json('data'));
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function coreUpdate(EngineProject $project, array $params): Response
    {
        return $this->engine->post($project->enginePath('wp/core/update'), $params);
    }

    /**
     * `wp core download` into the install directory (Engine 2.2.0):
     * `{locale?, version?, path?}` → `{data:{version, locale,
     * path}}`; 409 when core files are already there, 422 on a container
     * project or a bad locale/version (`WpCoreController::download`).
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function coreDownload(EngineProject $project, array $params): array
    {
        return Payload::object($this->engine->post($project->enginePath('wp/core/download'), $params)->json('data'));
    }

    /**
     * Create wp-config.php (`POST wp/config`, `WpConfigCreateRequest`:
     * dbname, dbuser, dbpass, dbhost, dbprefix, locale, force, path). Adding a
     * constant to an existing file is {@see setConfig()}.
     *
     * @param  array<string, mixed>  $params
     */
    public function createConfig(EngineProject $project, array $params): Response
    {
        return $this->engine->post($project->enginePath('wp/config'), $params);
    }

    /**
     * Install and activate a core language (`PUT wp/language {language, path?}`).
     *
     * @param  array<string, mixed>  $params
     */
    public function setLanguage(EngineProject $project, array $params): Response
    {
        return $this->engine->put($project->enginePath('wp/language'), $params);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function coreInstall(EngineProject $project, array $params): Response
    {
        return $this->engine->post($project->enginePath('wp/core/install'), $params);
    }

    /**
     * @return array<string, mixed>
     */
    public function maintenance(EngineProject $project): array
    {
        return Payload::object($this->engine->get($project->enginePath('wp/maintenance'), ['skip_plugins' => 1])->json('data'));
    }

    public function setMaintenance(EngineProject $project, bool $enabled): Response
    {
        return $this->engine->put($project->enginePath('wp/maintenance'), ['enabled' => $enabled]);
    }

    public function flushCache(EngineProject $project): Response
    {
        return $this->engine->post($project->enginePath('wp/cache/flush'));
    }

    /**
     * @return array<string, mixed>
     */
    public function config(EngineProject $project): array
    {
        // `type=all` lists constants and variables; `skip_plugins=1`
        // keeps a broken plugin from turning the listing into a 422.
        return Payload::object($this->engine->get($project->enginePath('wp/config'), ['type' => 'all', 'skip_plugins' => 1])->json('data'));
    }

    /**
     * One wp-config constant as wp-config.php defines it, read with WP-CLI
     * `config get`: the `wp/config` routes answer the database password and
     * every key and salt as `value: null, masked: true`
     * (Engine: core/app/System/Project/PhpHosting/WordPress/Config.php:52-87).
     * `config get` reads wp-config.php without loading WordPress. Null when the
     * constant is not defined (WP-CLI exits non-zero).
     */
    public function configValue(EngineProject $project, string $constant): ?string
    {
        $answer = Payload::object($this->engine->post($project->enginePath('wp/command'), [
            'args' => ['config', 'get', $constant, '--type=constant'],
        ])->json());

        $exitCode = Payload::int($answer['exit_code'] ?? null);
        if ($exitCode === null) {
            throw new EngineRequestException(502, 'The Engine did not answer the WP-CLI run.');
        }
        if ($exitCode !== 0) {
            return null;
        }

        // WP-CLI ends the value with one newline of its own.
        $stdout = Payload::string($answer['stdout'] ?? null);

        return str_ends_with($stdout, "\n") ? substr($stdout, 0, -1) : $stdout;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function setConfig(EngineProject $project, string $constant, array $params): Response
    {
        return $this->engine->put($project->enginePath('wp/config/'.rawurlencode($constant)), $params);
    }

    public function deleteConfig(EngineProject $project, string $constant, ?string $type = null): Response
    {
        return $this->engine->delete(
            $project->enginePath('wp/config/'.rawurlencode($constant)),
            $type !== null ? ['type' => $type] : [],
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function autoUpdate(EngineProject $project): array
    {
        return Payload::object($this->engine->get($project->enginePath('wp/auto-update'), ['skip_plugins' => 1])->json('data'));
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function setAutoUpdate(EngineProject $project, array $params): Response
    {
        return $this->engine->put($project->enginePath('wp/auto-update'), $params);
    }

    /**
     * Auto-updates on for one installed plugin or theme, every other item
     * keeping its own setting: {@see enableItemAutoUpdates()} with one slug.
     *
     * @param  'plugin'|'theme'  $type
     *
     * @throws \InvalidArgumentException a type or a name that is not a plugin or theme slug
     * @throws EngineRequestException an answer that is not the write's
     * @throws EngineValidationException the Engine refused the write (the item is not installed…)
     * @throws \RuntimeException WP-CLI failed
     */
    public function enableItemAutoUpdate(EngineProject $project, string $type, string $name): void
    {
        $this->enableItemAutoUpdates($project, $type, [$name]);
    }

    /**
     * Auto-updates on for installed plugins (or themes) by slug, every other
     * item keeping its own setting.
     *
     * An Engine that lists `wp_auto_update_items` (Engine 2.4.1) takes them in
     * `PUT wp/auto-update {plugin_items|theme_items: {<slug>: "on"}}`
     * (core/routes/api.php:426 -> `WpAutoUpdateController::update`), at most
     * {@see self::AUTO_UPDATE_ITEMS_PER_CALL} slugs a call; a slug that is not
     * installed refuses the whole call (422 `plugin_not_installed` /
     * `theme_not_installed`), so this runs after the install.
     *
     * An older Engine switches only a whole type there, so each slug runs
     * `wp plugin|theme auto-updates enable <slug>` on `POST wp/command`; WP-CLI
     * exits non-zero for an item already on, which is the state asked for.
     *
     * Every name must be a plugin or theme slug (the Engine's
     * `WpCliArgument::SLUG`), so WP-CLI never reads it as an option; nothing
     * is sent when one is not.
     *
     * @param  'plugin'|'theme'  $type
     * @param  list<string>  $names
     *
     * @throws \InvalidArgumentException a type or a name that is not a plugin or theme slug
     * @throws EngineRequestException an answer that is not the write's
     * @throws EngineValidationException the Engine refused the write (an item is not installed…)
     * @throws \RuntimeException WP-CLI failed
     */
    public function enableItemAutoUpdates(EngineProject $project, string $type, array $names): void
    {
        foreach ($names as $name) {
            if (! in_array($type, ['plugin', 'theme'], true) || preg_match('/\A[A-Za-z0-9_][A-Za-z0-9_.-]*\z/', $name) !== 1) {
                throw new \InvalidArgumentException('Auto-updates are enabled for plugin or theme slugs.');
            }
        }
        $names = array_values(array_unique($names));
        if ($names === []) {
            return;
        }

        if (! EngineFeatures::supports($this->engine, EngineFeatures::WP_AUTO_UPDATE_ITEMS)) {
            foreach ($names as $name) {
                $this->enableItemAutoUpdateByCommand($project, $type, $name);
            }

            return;
        }

        foreach (array_chunk($names, self::AUTO_UPDATE_ITEMS_PER_CALL) as $chunk) {
            $answer = $this->engine->put($project->enginePath('wp/auto-update'), [
                $type.'_items' => array_fill_keys($chunk, 'on'),
            ])->json('data');
            // The 200 echoes the fields written; anything else is no answer to the write.
            if (! is_array($answer)) {
                throw new EngineRequestException(502, 'The Engine did not answer the auto-update write.');
            }
        }
    }

    /**
     * @param  'plugin'|'theme'  $type
     */
    private function enableItemAutoUpdateByCommand(EngineProject $project, string $type, string $name): void
    {
        $answer = Payload::object($this->engine->post($project->enginePath('wp/command'), [
            'args' => [$type, 'auto-updates', 'enable', $name],
        ])->json());

        $exitCode = Payload::int($answer['exit_code'] ?? null);
        if ($exitCode === null) {
            throw new EngineRequestException(502, 'The Engine did not answer the WP-CLI run.');
        }
        if ($exitCode === 0) {
            return;
        }

        $output = Payload::string($answer['stderr'] ?? null).' '.Payload::string($answer['stdout'] ?? null);
        if (str_contains($output, 'already enabled')) {
            return;
        }

        throw new \RuntimeException(trim($output) !== '' ? trim($output) : "Enabling auto-updates for the {$type} {$name} failed.");
    }

    /**
     * @return mixed
     */
    public function option(EngineProject $project, string $option): mixed
    {
        return $this->engine->get($project->enginePath('wp/options/'.rawurlencode($option)), ['skip_plugins' => 1])->json('data');
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function setOption(EngineProject $project, string $option, array $params): Response
    {
        return $this->engine->put($project->enginePath('wp/options/'.rawurlencode($option)), $params);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function plugins(EngineProject $project): array
    {
        return Payload::objects($this->engine->get($project->enginePath('wp/plugins'), ['fields' => self::LIST_FIELDS, 'skip_plugins' => 1])->json('data'));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function searchPlugins(EngineProject $project, string $term): array
    {
        return Payload::objects($this->engine->get($project->enginePath('wp/plugins/search'), [
            'term' => $term,
            'fields' => self::PLUGIN_SEARCH_FIELDS,
            'skip_plugins' => 1,
        ])->json('data'));
    }

    /**
     * @return array<string, mixed>
     */
    public function plugin(EngineProject $project, string $plugin): array
    {
        return Payload::object($this->engine->get($project->enginePath('wp/plugins/'.rawurlencode($plugin)), ['skip_plugins' => 1])->json('data'));
    }

    /**
     * WP-CLI `plugin is-installed`: `{plugin, installed}` (Engine
     * `core/routes/api.php:268` → `WpPluginController::installed`; a site that
     * fails to load is a 422, never `installed: false`).
     *
     * @return array<string, mixed>
     */
    public function pluginInstalled(EngineProject $project, string $plugin): array
    {
        return Payload::object($this->engine->get($project->enginePath('wp/plugins/'.rawurlencode($plugin).'/installed'), ['skip_plugins' => 1])->json('data'));
    }

    public function activatePlugin(EngineProject $project, string $plugin): Response
    {
        return $this->engine->post($project->enginePath('wp/plugins/'.rawurlencode($plugin).'/activate'));
    }

    public function deactivatePlugin(EngineProject $project, string $plugin): Response
    {
        return $this->engine->post($project->enginePath('wp/plugins/'.rawurlencode($plugin).'/deactivate'));
    }

    public function updatePlugin(EngineProject $project, string $plugin): Response
    {
        return $this->engine->post($project->enginePath('wp/plugins/'.rawurlencode($plugin).'/update'));
    }

    public function deletePlugin(EngineProject $project, string $plugin): Response
    {
        return $this->engine->delete($project->enginePath('wp/plugins/'.rawurlencode($plugin)));
    }

    /**
     * `POST wp/plugins/install` with exactly one of `slug` (wordpress.org),
     * `url` (an HTTPS ZIP the Engine downloads) or `file` (a ZIP in the
     * project home, e.g. one put there with `FilesApi::upload()`, which the
     * Engine removes once it has read it), and optionally `force` (replace an
     * installed copy in place, so an active plugin stays active). From a ZIP
     * the answer's `data` also says `action` (installed|updated),
     * `version_before`/`version_after` and `status_before`/`status_after`; a
     * ZIP that holds no plugin is a 422 `url_not_a_package` /
     * `file_not_a_package`; an Engine before 2.4.1 takes no `url` or `file`
     * and answers a 422 `unknown_field`.
     *
     * @param  array<string, mixed>  $params
     */
    public function installPlugin(EngineProject $project, array $params): Response
    {
        return $this->engine->post($project->enginePath('wp/plugins/install'), $params);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function themes(EngineProject $project): array
    {
        return Payload::objects($this->engine->get($project->enginePath('wp/themes'), ['fields' => self::LIST_FIELDS, 'skip_plugins' => 1])->json('data'));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function searchThemes(EngineProject $project, string $term): array
    {
        return Payload::objects($this->engine->get($project->enginePath('wp/themes/search'), [
            'term' => $term,
            'fields' => self::THEME_SEARCH_FIELDS,
            'skip_plugins' => 1,
        ])->json('data'));
    }

    /**
     * WP-CLI `theme is-installed`: `{theme, installed}` (Engine
     * `core/routes/api.php:300` → `WpThemeController::installed`; a site that
     * fails to load is a 422, never `installed: false`).
     *
     * @return array<string, mixed>
     */
    public function themeInstalled(EngineProject $project, string $theme): array
    {
        if (self::isNestedTheme($theme)) {
            // `is-installed` exits 1 for a theme WordPress does not have.
            return ['theme' => $theme, 'installed' => Payload::int($this->runThemeCommand($project, 'is-installed', $theme)->json('exit_code')) === 0];
        }

        return Payload::object($this->engine->get($project->enginePath('wp/themes/'.rawurlencode($theme).'/installed'), ['skip_plugins' => 1])->json('data'));
    }

    /**
     * @throws EngineValidationException WP-CLI refused a nested theme ({@see self::NESTED_THEME})
     */
    public function activateTheme(EngineProject $project, string $theme): Response
    {
        if (self::isNestedTheme($theme)) {
            return $this->themeCommand($project, 'activate', $theme);
        }

        return $this->engine->post($project->enginePath('wp/themes/'.rawurlencode($theme).'/activate'));
    }

    /**
     * @throws EngineValidationException WP-CLI refused a nested theme ({@see self::NESTED_THEME})
     */
    public function updateTheme(EngineProject $project, string $theme): Response
    {
        if (self::isNestedTheme($theme)) {
            return $this->themeCommand($project, 'update', $theme);
        }

        return $this->engine->post($project->enginePath('wp/themes/'.rawurlencode($theme).'/update'));
    }

    /**
     * @throws EngineValidationException WP-CLI refused a nested theme ({@see self::NESTED_THEME})
     */
    public function deleteTheme(EngineProject $project, string $theme): Response
    {
        if (self::isNestedTheme($theme)) {
            return $this->themeCommand($project, 'delete', $theme);
        }

        return $this->engine->delete($project->enginePath('wp/themes/'.rawurlencode($theme)));
    }

    public static function isNestedTheme(string $theme): bool
    {
        return preg_match('#\A(?:'.self::NESTED_THEME.')\z#', $theme) === 1;
    }

    /**
     * `wp theme <verb> <theme>`, refused when it exits non-zero.
     *
     * @throws EngineValidationException
     */
    private function themeCommand(EngineProject $project, string $verb, string $theme): Response
    {
        $response = $this->runThemeCommand($project, $verb, $theme);
        if (Payload::int($response->json('exit_code')) !== 0) {
            $error = trim((string) preg_replace('/^Error:\s*/', '', trim(Payload::string($response->json('stderr')))));
            $message = $error !== '' ? $error : "WordPress could not {$verb} the theme '{$theme}'.";

            throw new EngineValidationException($message, ['theme' => [$message]], [], $response);
        }

        return $response;
    }

    /**
     * `wp theme <verb> <theme>` on `POST wp/command` (`WpCliController::run`): the bare `{exit_code, stdout, stderr}`.
     */
    private function runThemeCommand(EngineProject $project, string $verb, string $theme): Response
    {
        $response = $this->engine->post($project->enginePath('wp/command'), ['args' => ['theme', $verb, $theme]]);
        if (Payload::int($response->json('exit_code')) === null) {
            throw new EngineRequestException(502, 'The Engine did not answer the WP-CLI run.');
        }

        return $response;
    }

    /**
     * `POST wp/themes/install`: the body and answer of {@see installPlugin()}
     * for a theme (an active theme stays active).
     *
     * @param  array<string, mixed>  $params
     */
    public function installTheme(EngineProject $project, array $params): Response
    {
        return $this->engine->post($project->enginePath('wp/themes/install'), $params);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function users(EngineProject $project, ?string $role = null): array
    {
        return Payload::objects($this->engine->get($project->enginePath('wp/users'), array_filter([
            'skip_plugins' => 1,
            'role' => $role,
        ], static fn ($v) => $v !== null && $v !== ''))->json('data'));
    }

    /**
     * @param  array<string, mixed>  $params  {login, email, password, role…}
     * @return array<string, mixed>
     */
    public function createUser(EngineProject $project, array $params): array
    {
        return Payload::object($this->engine->post($project->enginePath('wp/users'), $params)->json('data'));
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function updateUser(EngineProject $project, string $user, array $params): array
    {
        return Payload::object($this->engine->put($project->enginePath('wp/users/'.rawurlencode($user)), $params)->json('data'));
    }

    public function deleteUser(EngineProject $project, string $user): Response
    {
        return $this->engine->delete($project->enginePath('wp/users/'.rawurlencode($user)));
    }

    /**
     * @return array<string, mixed>
     */
    public function setUserPassword(EngineProject $project, string $user, string $password): array
    {
        return Payload::object($this->engine->put($project->enginePath('wp/users/'.rawurlencode($user).'/password'), [
            'password' => $password,
        ])->json('data'));
    }

    /**
     * @return array<string, mixed>
     */
    public function userSso(EngineProject $project, string $user): array
    {
        return Payload::object($this->engine->post($project->enginePath('wp/users/'.rawurlencode($user).'/sso'))->json('data'));
    }

    /**
     * Run one WP-CLI argument list on the install (`POST wp/command {args}`,
     * `WpCliController::run`), for a step no named endpoint covers – an
     * administrator's own `wp eval` script, a plugin's own command. The
     * install's `path` goes with it like on every other call. The answer is
     * bare `{exit_code, stdout, stderr}` (no `data` wrapper); a non-zero exit
     * is not an HTTP error, the caller reads `exit_code`.
     *
     * @param  list<string>  $args
     * @return array<string, mixed>
     */
    public function command(EngineProject $project, array $args): array
    {
        return Payload::object($this->engine->post($project->enginePath('wp/command'), ['args' => $args])->json());
    }
}
