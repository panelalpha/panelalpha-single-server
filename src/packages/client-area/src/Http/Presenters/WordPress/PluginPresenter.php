<?php

namespace PanelAlpha\ClientArea\Http\Presenters\WordPress;

use PanelAlpha\ClientArea\Contracts\WordPressBlacklist;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressAsyncStatus;
use PanelAlpha\ClientArea\Support\EngineText;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\Support\WordPressSlugs;

/**
 * Shapes a WordPress plugin row the way the CA reads it (old
 * `packages/api/app/Http/Resources/PluginResource.php:168-183`): the Engine
 * `wp/plugins` list (WP-CLI `plugin list --format=json`) plus the panel-owned
 * `async_status` and the CA-gated placeholders. `async_message` is why the
 * row's last install or update failed (the text its notification gave), null
 * unless it failed.
 */
final class PluginPresenter
{
    /**
     * An install the queue never finished (a lost or killed job) longer ago
     * than the job may run (RunWordPressActionJob::$timeout, 1700 s) plus a
     * queue wait is not shown as "Installing".
     */
    public const int STUCK_STATUS_SECONDS = 7200;

    public function __construct(private readonly WordPressBlacklist $blacklist) {}

    /**
     * @param  list<array<string, mixed>>  $plugins
     * @param  bool  $withFailedInstalls  also the rows of recent installs that failed and left nothing listed
     * @return list<array<string, mixed>>
     */
    public function presentList(Application $application, array $plugins, bool $withFailedInstalls = false): array
    {
        [$statuses, $messages] = self::asyncStatus($application, WordPressAsyncStatus::PLUGIN);
        $notToActivate = $this->blacklist->pluginsNotToActivate($application);

        $rows = array_map(function (array $plugin) use ($application, $statuses, $messages, $notToActivate): array {
            $name = Payload::string($plugin['name'] ?? '');

            return $this->present($application, $plugin, $statuses[$name] ?? [], $notToActivate, $messages[$name] ?? null);
        }, $plugins);

        // Old `PluginCollection::fromRemoteApp:56-64`: a pending
        // or running operation on a plugin WordPress does not list yet (an
        // install) is shown as its own row; the panel keeps no plugin details,
        // so the row carries the name and the placeholders.
        $listed = array_flip(array_map(static fn (array $plugin): string => Payload::string($plugin['name'] ?? ''), $plugins));
        $stuck = $statuses === [] ? [] : $this->stuckNames($application);
        $failed = $statuses === [] || ! $withFailedInstalls ? [] : WordPressAsyncStatus::recentFailedInstalls($application->id, WordPressAsyncStatus::PLUGIN);
        foreach ($statuses as $name => $status) {
            if (isset($listed[$name]) || isset($stuck[$name])) {
                continue;
            }
            if (array_intersect([WordPressAsyncStatus::PENDING, WordPressAsyncStatus::IN_PROGRESS], $status) === [] && ! isset($failed[$name])) {
                continue;
            }

            $rows[] = $this->present($application, ['name' => $name], $status, $notToActivate, $messages[$name] ?? null);
        }

        return $rows;
    }

    /**
     * `activation_disabled`: the plan does not let the plugin be activated (old
     * `PluginCollection::fromRemoteApp` :25-50, the plugin's name in
     * `Plan::getPluginsToDeactivation()`); the CA then greys out its
     * activation toggle.
     *
     * @param  array<string, mixed>  $plugin
     * @param  array<string, string>  $asyncStatus
     * @param  list<string>|null  $notToActivate  the plan's list, read once per list (null: read it here)
     * @param  string|null  $asyncMessage  why the last install or update failed
     * @return array<string, mixed>
     */
    public function present(Application $application, array $plugin, array $asyncStatus = [], ?array $notToActivate = null, ?string $asyncMessage = null): array
    {
        $notToActivate ??= $this->blacklist->pluginsNotToActivate($application);

        return [
            'name' => $plugin['name'] ?? null,
            'status' => $plugin['status'] ?? null,
            'update' => $plugin['update'] ?? null,
            'version' => $plugin['version'] ?? null,
            // Listed with `WordPressApi::LIST_FIELDS`, which asks for both.
            'title' => $plugin['title'] ?? null,
            'description' => $plugin['description'] ?? null,
            'update_version' => $plugin['update_version'] ?? null,
            'application_id' => $application->id,
            'async_status' => $asyncStatus,
            'async_message' => in_array(WordPressAsyncStatus::FAILED, $asyncStatus, true) && $asyncMessage !== null ? EngineText::forClient($asyncMessage) : null,
            'featured' => false,
            'activation_disabled' => WordPressSlugs::pluginListed(Payload::string($plugin['name'] ?? null), $notToActivate),
        ];
    }

    /**
     * A wordpress.org search row as the CA reads it (NewPluginCard/
     * NewPluginTable): the raw Engine row (WP-CLI `plugin search --format=json`
     * carries `slug`/`rating`/`active_installs`, which the install action and
     * the rating/installs badges need) plus the CA's defaults. `presentList()`
     * is for an *installed* plugin and would drop those keys.
     *
     * @param  array<string, mixed>  $plugin
     * @return array<string, mixed>
     */
    public function presentSearch(array $plugin): array
    {
        return array_merge([
            'name' => $plugin['name'] ?? null,
            'status' => $plugin['status'] ?? null,
            'update' => $plugin['update'] ?? null,
            'version' => $plugin['version'] ?? null,
            'title' => $plugin['title'] ?? null,
            'description' => $plugin['description'] ?? null,
            'update_version' => $plugin['update_version'] ?? null,
            'application_id' => null,
            'async_status' => [],
            'featured' => false,
            'activation_disabled' => false,
            'slug' => $plugin['slug'] ?? null,
            'rating' => $plugin['rating'] ?? null,
            'active_installs' => $plugin['active_installs'] ?? null,
            'short_description' => $plugin['short_description'] ?? null,
            'tested' => $plugin['tested'] ?? null,
            'id' => $plugin['id'] ?? null,
        ], $plugin);
    }

    /**
     * The unlisted rows still pending or running after
     * {@see self::STUCK_STATUS_SECONDS}.
     *
     * @return array<string, true>
     */
    private function stuckNames(Application $application): array
    {
        $names = WordPressAsyncStatus::query()
            ->where('application_id', $application->id)
            ->where('type', WordPressAsyncStatus::PLUGIN)
            ->whereIn('status', [WordPressAsyncStatus::PENDING, WordPressAsyncStatus::IN_PROGRESS])
            ->where('updated_at', '<', now()->subSeconds(self::STUCK_STATUS_SECONDS))
            ->pluck('name')
            ->all();

        return array_fill_keys(array_map(Payload::string(...), $names), true);
    }

    /**
     * The async statuses of the project's plugins or themes, and the reasons
     * of the failed ones.
     *
     * @return array{0: array<string, array<string, string>>, 1: array<string, string>}  [name => {action: status}, name => message]
     */
    public static function asyncStatus(Application $application, string $type): array
    {
        $map = [];
        $messages = [];
        foreach (WordPressAsyncStatus::query()->where('application_id', $application->id)->where('type', $type)->get() as $row) {
            $map[$row->name][$row->action] = $row->status;
            if ($row->status === WordPressAsyncStatus::FAILED && $row->message !== null && $row->message !== '') {
                $messages[$row->name] = $row->message;
            }
        }

        return [$map, $messages];
    }
}
