<?php

namespace PanelAlpha\ClientArea\Projects;

use Illuminate\Support\Facades\Log;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Api\WordPressApi;
use PanelAlpha\EngineClient\EngineProject;
use Throwable;

/**
 * A plugin or theme the panel installs gets auto-updates when the project's
 * plugins (or themes) have them on, for all or only some of them – as the
 * old panel did (`AbstractWordpress::installWithAutoUpdatePolicy()`). The
 * setting is read before the install, so the new item does not count; an
 * item that was there already keeps its own setting. A project whose
 * plugins (or themes) all have auto-updates off gets none for the new one.
 *
 * Neither the read nor the enabling can fail the install: each is logged
 * and the install goes on, or stays done.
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
     * @param  self::PLUGIN|self::THEME  $type
     */
    private static function onForNewItem(WordPressApi $api, EngineProject $project, string $type, string $slug): bool
    {
        try {
            $settings = $api->autoUpdate($project);
        } catch (Throwable $e) {
            Log::warning('Could not read WordPress auto-updates before the install; the new item gets none.', self::context($project, $type, $slug, $e));

            return false;
        }

        $items = Payload::object($settings[$type.'_items'] ?? null);
        if (array_key_exists($slug, $items)) {
            return false;
        }

        return WordPressService::autoUpdateCoverage($items, $settings[$type.'s'] ?? null) !== 'none';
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
