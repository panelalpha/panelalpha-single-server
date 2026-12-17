<?php

namespace PanelAlpha\ClientArea\Http\Presenters\WordPress;

use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressAsyncStatus;
use PanelAlpha\ClientArea\Support\EngineText;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * Shapes a WordPress theme row the way the CA reads it (old
 * `packages/api/app/Http/Resources/ThemeResource.php:79-91`): the Engine
 * `wp/themes` list plus the panel-owned `async_status`, and `async_message`:
 * why the row's last install or update failed, null unless it failed.
 */
final class ThemePresenter
{
    /**
     * @param  list<array<string, mixed>>  $themes
     * @param  bool  $withFailedInstalls  also the rows of recent installs that failed and left nothing listed
     * @return list<array<string, mixed>>
     */
    public function presentList(Application $application, array $themes, bool $withFailedInstalls = false): array
    {
        [$statuses, $messages] = PluginPresenter::asyncStatus($application, WordPressAsyncStatus::THEME);

        $rows = array_map(function (array $theme) use ($application, $statuses, $messages): array {
            $name = Payload::string($theme['name'] ?? '');

            return $this->present($application, $theme, $statuses[$name] ?? [], $messages[$name] ?? null);
        }, $themes);
        if (! $withFailedInstalls || $statuses === []) {
            return $rows;
        }

        $listed = array_flip(array_map(static fn (array $theme): string => Payload::string($theme['name'] ?? ''), $themes));
        foreach (array_keys(WordPressAsyncStatus::recentFailedInstalls($application->id, WordPressAsyncStatus::THEME)) as $name) {
            if (! isset($listed[$name])) {
                $rows[] = $this->present($application, ['name' => $name], $statuses[$name] ?? [], $messages[$name] ?? null);
            }
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $theme
     * @param  array<string, string>  $asyncStatus
     * @param  string|null  $asyncMessage  why the last install or update failed
     * @return array<string, mixed>
     */
    public function present(Application $application, array $theme, array $asyncStatus = [], ?string $asyncMessage = null): array
    {
        return [
            'type' => 'marketplace',
            'name' => $theme['name'] ?? null,
            'status' => $theme['status'] ?? null,
            'update' => self::update($theme['update'] ?? null),
            'version' => $theme['version'] ?? null,
            'title' => $theme['title'] ?? null,
            'description' => $theme['description'] ?? null,
            'update_version' => $theme['update_version'] ?? null,
            'zip_path' => null,
            'application_id' => $application->id,
            'async_status' => $asyncStatus,
            'async_message' => in_array(WordPressAsyncStatus::FAILED, $asyncStatus, true) && $asyncMessage !== null ? EngineText::forClient($asyncMessage) : null,
        ];
    }

    /**
     * The CA reads `available` or `none`. WP-CLI also answers other words for
     * a theme it cannot update, e.g. `version higher than expected` for a
     * bundled theme newer than wordpress.org's; those are not an update.
     */
    private static function update(mixed $update): mixed
    {
        return $update === null || $update === 'available' ? $update : 'none';
    }

    /**
     * A wordpress.org search row as the CA reads it (NewThemeCard/
     * NewThemeTable): the raw Engine row (WP-CLI `theme search --format=json`
     * carries `slug`/`rating`, which the install action and the rating badge
     * need) plus the CA's defaults. `presentList()` is for an *installed* theme
     * and would drop those keys.
     *
     * @param  array<string, mixed>  $theme
     * @return array<string, mixed>
     */
    public function presentSearch(array $theme): array
    {
        return array_merge([
            'type' => 'marketplace',
            'name' => $theme['name'] ?? null,
            'status' => $theme['status'] ?? null,
            'update' => $theme['update'] ?? null,
            'version' => $theme['version'] ?? null,
            'title' => $theme['title'] ?? null,
            'description' => $theme['description'] ?? null,
            'update_version' => $theme['update_version'] ?? null,
            'zip_path' => null,
            'application_id' => null,
            'async_status' => [],
            'featured' => false,
            'slug' => $theme['slug'] ?? null,
            'rating' => $theme['rating'] ?? null,
            'screenshot_url' => $theme['screenshot_url'] ?? null,
            'preview_url' => $theme['preview_url'] ?? null,
            'id' => $theme['id'] ?? null,
        ], $theme);
    }
}
