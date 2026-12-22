<?php

namespace PanelAlpha\ClientArea\Projects;

use Illuminate\Support\Facades\Log;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Api\WordPressApi;
use PanelAlpha\EngineClient\EngineProject;
use Throwable;

/**
 * A plugin or theme the panel installs, or a theme a core update brings,
 * gets auto-updates when the project's plugins (or themes) have them on, for
 * all or only some of them – as the old panel did
 * (`AbstractWordpress::installWithAutoUpdatePolicy()`). The
 * setting is read before the install, so the new item does not count; an
 * item that was there already keeps its own setting. A project whose
 * plugins (or themes) all have auto-updates off gets none for the new one.
 *
 * Neither the read nor the enabling can fail the install or the update:
 * each is logged and the change goes on, or stays done.
 */
final class NewItemAutoUpdates
{
    public const string PLUGIN = 'plugin';

    public const string THEME = 'theme';

    /**
     * Run `$install` for the plugin or theme `$slug` and, when the project's
     * plugins (or themes) had auto-updates on before it, turn them on for it.
     *
     * @template T
     *
     * @param  self::PLUGIN|self::THEME  $type
     * @param  callable(): T  $install
     * @return T what `$install` returned
     */
    public static function install(WordPressApi $api, EngineProject $project, string $type, string $slug, callable $install): mixed
    {
        $enable = self::onForNewItem($api, $project, $type, $slug);

        $result = $install();

        if ($enable) {
            try {
                $api->enableItemAutoUpdate($project, $type, $slug);
            } catch (Throwable $e) {
                Log::warning('Could not enable WordPress auto-updates for the newly installed item.', self::context($project, $type, $slug, $e));
            }
        }

        return $result;
    }

    /**
     * Run the core update `$update` and give the themes it brings (a new
     * release's default theme) auto-updates when the project's themes had them
     * on before it, as for a theme the panel installs.
     *
     * @template T
     *
     * @param  callable(): T  $update
     * @return T what `$update` returned
     */
    public static function coreUpdate(WordPressApi $api, EngineProject $project, callable $update): mixed
    {
        $before = self::settings($api, $project, self::THEME, 'core');
        $themesBefore = Payload::object($before[self::THEME.'_items'] ?? null);

        $result = $update();

        if ($before !== null && self::coverage($before, self::THEME) !== 'none') {
            try {
                $added = array_keys(array_diff_key(Payload::object($api->autoUpdate($project)[self::THEME.'_items'] ?? null), $themesBefore));
                $api->enableItemAutoUpdates($project, self::THEME, array_values(array_filter($added, is_string(...))));
            } catch (Throwable $e) {
                Log::warning('Could not enable WordPress auto-updates for the themes the core update added.', self::context($project, self::THEME, 'core', $e));
            }
        }

        return $result;
    }

    /**
     * @param  self::PLUGIN|self::THEME  $type
     */
    private static function onForNewItem(WordPressApi $api, EngineProject $project, string $type, string $slug): bool
    {
        $settings = self::settings($api, $project, $type, $slug);
        if ($settings === null || array_key_exists($slug, Payload::object($settings[$type.'_items'] ?? null))) {
            return false;
        }

        return self::coverage($settings, $type) !== 'none';
    }

    /**
     * The project's auto-update settings before the change; null, logged, when they cannot be read.
     *
     * @param  self::PLUGIN|self::THEME  $type
     * @return array<string, mixed>|null
     */
    private static function settings(WordPressApi $api, EngineProject $project, string $type, string $slug): ?array
    {
        try {
            return $api->autoUpdate($project);
        } catch (Throwable $e) {
            Log::warning('Could not read WordPress auto-updates before the change; the new items get none.', self::context($project, $type, $slug, $e));

            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  self::PLUGIN|self::THEME  $type
     * @return 'all'|'partial'|'none'
     */
    private static function coverage(array $settings, string $type): string
    {
        return WordPressService::autoUpdateCoverage($settings[$type.'_items'] ?? null, $settings[$type.'s'] ?? null);
    }

    /**
     * @return array<string, mixed>
     */
    private static function context(EngineProject $project, string $type, string $slug, Throwable $e): array
    {
        return [
            'project' => $project->username,
            'type' => $type,
            'slug' => $slug,
            'error' => mb_substr($e->getMessage(), 0, 500),
        ];
    }
}
