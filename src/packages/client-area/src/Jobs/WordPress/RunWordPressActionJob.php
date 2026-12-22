<?php

namespace PanelAlpha\ClientArea\Jobs\WordPress;

use PanelAlpha\ClientArea\Contracts\ChangesOutsideThePanel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\Response;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PanelAlpha\EngineClient\Api\WordPressApi;
use PanelAlpha\EngineClient\EngineProject;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;
use PanelAlpha\EngineClient\Exceptions\ProjectProtectedException;
use PanelAlpha\ClientArea\Http\Presenters\WordPress\PluginPresenter;
use PanelAlpha\ClientArea\Http\Presenters\WordPress\ThemePresenter;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressAsyncStatus;
use PanelAlpha\ClientArea\Projects\NewItemAutoUpdates;
use PanelAlpha\ClientArea\Projects\ProjectWordPressDetails;
use PanelAlpha\ClientArea\Events\ClientAreaNotificationRequested;
use PanelAlpha\ClientArea\Support\EngineErrors;
use PanelAlpha\ClientArea\Support\EngineText;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\Support\ProtectedProject;
use Throwable;

/**
 * Runs one Engine WordPress action the CA treats as async (plugin/theme install
 * & update, core update): `wp/*` is synchronous but the CA shows a spinner and
 * waits for a notification.
 *
 * Runs on the install workers' `wordpress` queue (`database-long` connection)
 * with a per-call Engine timeout long enough for WP-CLI and no automatic retry.
 * The same action of the same item is queued once, so a repeated request adds
 * no second job whose `pending` would outlast the first one's result. It
 * persists the panel-owned `async_status` (pending → finished/failed) and sends
 * the plugin/theme row built from the Engine's final state (the CA matches on
 * `item.name`); `failed()` always ends the spinner with a generic message.
 */
final class RunWordPressActionJob implements ShouldBeUniqueUntilProcessing, ShouldQueue, ChangesOutsideThePanel
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const PLUGIN_INSTALL = 'plugin.install';
    public const PLUGIN_UPDATE = 'plugin.update';
    public const THEME_INSTALL = 'theme.install';
    public const THEME_UPDATE = 'theme.update';
    public const CORE_UPDATE = 'core.update';

    /**
     * A framework failure (timeout, MaxAttemptsExceeded) never forwards its raw
     * text to the CA.
     */
    public const GENERIC_FAILURE = 'The WordPress action failed.';

    public int $tries = 1;

    /** The longest a job runs; an async status row older than this is not of a running job. */
    public const int TIMEOUT_SECONDS = 1700;

    public int $timeout = self::TIMEOUT_SECONDS;

    public const QUEUE = 'wordpress';

    public const CONNECTION = 'database-long';

    /** WP-CLI can run for minutes; the default 30 s would fail it. */
    public const ENGINE_TIMEOUT_SECONDS = 600;

    /** The backup an update waits for is polled every this many seconds, at most BACKUP_POLLS times. */
    public const BACKUP_POLL_SECONDS = 5;

    public const BACKUP_POLLS = 240;

    /** A backup that failed or was cancelled stops the update it was made for. */
    public const BACKUP_FAILED = 'The backup before the update failed, so WordPress was not updated.';

    /** A catalogue plugin that is already installed under another name (WordPress's bundled `hello` is wordpress.org's `hello-dolly`). */
    public const ALREADY_INSTALLED = '%s is already installed (as "%s"). Activate it on the Installed tab instead of installing a second copy.';

    public const BACKUP_TIMEOUT = 'The backup before the update did not finish in time, so WordPress was not updated.';

    /**
     * @param  array<string, mixed>  $payload  install params (slug/url) or the core version
     * @param  string|null  $itemType  plugin | theme | core
     * @param  string|null  $itemName
     * @param  string|null  $itemAction  install | update
     * @param  int|null  $backupTaskId  a backup the panel started and this action waits for
     */
    public function __construct(
        public readonly int $applicationId,
        public readonly string $action,
        public readonly string $finishedType,
        public readonly string $failedType,
        public readonly array $payload = [],
        public readonly ?string $itemType = null,
        public readonly ?string $itemName = null,
        public readonly ?string $itemAction = null,
        public readonly ?int $backupTaskId = null,
    ) {
        $this->onQueue(self::QUEUE);
        $this->onConnection(self::CONNECTION);
    }

    /** A lock left by a lost job lets the same action be queued again after this long. */
    public function uniqueFor(): int
    {
        return self::TIMEOUT_SECONDS;
    }

    public function uniqueId(): string
    {
        return implode(':', [
            $this->applicationId,
            $this->action,
            $this->itemType ?? '',
            $this->itemName ?? '',
            md5((string) json_encode([$this->payload, $this->backupTaskId])),
        ]);
    }

    public function handle(PluginPresenter $plugins, ThemePresenter $themes): void
    {
        $application = Application::query()->find($this->applicationId);
        if ($application === null) {
            return;
        }

        $api = new WordPressApi($application->engine()->withTimeout(self::ENGINE_TIMEOUT_SECONDS), $application->wordpressInstallPath());

        try {
            // The CA gates its update spinner on async_status.update, so
            // `in_progress` is written before the Engine runs.
            $this->mark(WordPressAsyncStatus::IN_PROGRESS);
            $this->run($api, $application);
        } catch (EngineException|EngineValidationException|ProjectProtectedException|ValidationException $e) {
            // An Engine 422 and a protected-project refusal are not
            // EngineExceptions – catch them too.
            report($e);
            $message = $this->engineMessage($e);
            $this->mark(WordPressAsyncStatus::FAILED, $message);

            $payload = $this->payload($api, $application, WordPressAsyncStatus::FAILED, $plugins, $themes);
            if ($message !== null) {
                $payload['message'] = $message;
            }

            ClientAreaNotificationRequested::dispatch($application, $this->failedType, extra: $payload, isError: true, includeInstance: ! $this->hasItem());

            return;
        }

        $this->mark(WordPressAsyncStatus::FINISHED);
        // A core or plugin change moves the versions the Installation card shows.
        app(ProjectWordPressDetails::class)->refresh($application);
        ClientAreaNotificationRequested::dispatch(
            $application,
            $this->finishedType,
            extra: $this->payload($api, $application, WordPressAsyncStatus::FINISHED, $plugins, $themes),
            includeInstance: ! $this->hasItem(),
        );
    }

    public function failed(?Throwable $exception = null): void
    {
        $application = Application::query()->find($this->applicationId);
        if ($application === null) {
            return;
        }

        $this->mark(WordPressAsyncStatus::FAILED, self::GENERIC_FAILURE);

        $payload = $this->presenterRow($application, WordPressAsyncStatus::FAILED);

        ClientAreaNotificationRequested::dispatch(
            $application,
            $this->failedType,
            message: self::GENERIC_FAILURE,
            extra: $payload,
            isError: true,
            includeInstance: ! $this->hasItem(),
        );
    }

    private function run(WordPressApi $api, Application $application): void
    {
        match ($this->action) {
            self::PLUGIN_INSTALL => $this->install($api, $application, NewItemAutoUpdates::PLUGIN),
            self::PLUGIN_UPDATE => $api->updatePlugin($application->engineProject(), $this->itemName ?? ''),
            self::THEME_INSTALL => $this->install($api, $application, NewItemAutoUpdates::THEME),
            self::THEME_UPDATE => $api->updateTheme($application->engineProject(), $this->itemName ?? ''),
            self::CORE_UPDATE => $this->coreUpdate($api, $application),
            default => throw new \InvalidArgumentException("Unknown WordPress action: {$this->action}"),
        };
    }

    /**
     * A plugin or theme install; the new item gets auto-updates when the
     * project's plugins (or themes) have them on ({@see NewItemAutoUpdates}).
     *
     * @param  NewItemAutoUpdates::PLUGIN|NewItemAutoUpdates::THEME  $type
     */
    private function install(WordPressApi $api, Application $application, string $type): Response
    {
        $project = $application->engineProject();
        $params = $this->installParams();
        if ($type === NewItemAutoUpdates::PLUGIN && empty($params['force'])) {
            $this->refuseAnInstalledCopy($api, $project, Payload::string($params['slug'] ?? null));
        }

        $slug = Payload::string($params['slug'] ?? null);
        $response = NewItemAutoUpdates::install($api, $project, $type, $slug, static fn () => $type === NewItemAutoUpdates::THEME
            ? $api->installTheme($project, $params)
            : $api->installPlugin($project, $params));

        // `activate` (the one-click WooCommerce install) turns the new plugin on: the Engine's
        // install only downloads it (`wp plugin install`, no --activate). WooCommerce creates its
        // Shop, Cart, Checkout and My account pages itself on its first activation (WC_Install::install).
        if ($type === NewItemAutoUpdates::PLUGIN && ! empty($this->payload['activate'])) {
            $api->activatePlugin($project, $slug);
        }

        return $response;
    }

    /**
     * A plugin installed under another name whose title is this slug (`hello`,
     * "Hello Dolly", for `hello-dolly`): `wp plugin install` would add a second
     * copy next to it. A list the Engine cannot give does not stop the install.
     */
    private function refuseAnInstalledCopy(WordPressApi $api, EngineProject $project, string $slug): void
    {
        try {
            $installed = $api->plugins($project);
        } catch (Throwable $e) {
            report($e);

            return;
        }

        foreach ($installed as $row) {
            $name = Payload::string($row['name'] ?? null);
            $title = Payload::string($row['title'] ?? null);
            if ($name !== '' && $name !== $slug && $title !== '' && Str::slug($title) === $slug) {
                throw ValidationException::withMessages(['slug' => [sprintf(self::ALREADY_INSTALLED, $title, $name)]]);
            }
        }
    }

    /**
     * The core update: when the dialog's backup box started one, the update waits
     * for that backup (a failed one stops it) and then runs. The themes it brings
     * get auto-updates as a theme the panel installs does
     * ({@see NewItemAutoUpdates::coreUpdate()}).
     */
    private function coreUpdate(WordPressApi $api, Application $application): void
    {
        $project = $application->engineProject();
        $version = array_filter(['version' => $this->payload['version'] ?? null], static fn ($v) => $v !== null && $v !== '');

        NewItemAutoUpdates::coreUpdate($api, $project, function () use ($api, $application, $project, $version): void {
            $this->waitForBackup($application);
            $api->coreUpdate($project, $version);
        });
    }

    /**
     * Polls the Engine task of the backup the panel started before queuing this
     * update. An Engine hiccup only delays the next poll; a backup that ends
     * other than completed is the update's failure, with its own message.
     */
    private function waitForBackup(Application $application): void
    {
        if ($this->backupTaskId === null) {
            return;
        }

        for ($poll = 0; $poll < self::BACKUP_POLLS; $poll++) {
            try {
                $status = Payload::string($application->engine()->task($this->backupTaskId)['status'] ?? '');
            } catch (Throwable $e) {
                report($e);
                $status = '';
            }

            if ($status === 'completed') {
                return;
            }
            if (in_array($status, ['failed', 'cancelled'], true)) {
                throw ValidationException::withMessages([self::BACKUP_FAILED]);
            }

            Sleep::sleep(self::BACKUP_POLL_SECONDS);
        }

        throw ValidationException::withMessages([self::BACKUP_TIMEOUT]);
    }

    /**
     * @return array<string, mixed>
     */
    private function installParams(): array
    {
        // The Engine's install takes `slug` and `force` (WpPluginInstallRequest /
        // WpThemeInstallRequest); `force` reinstalls over an existing copy.
        return array_filter([
            'slug' => $this->payload['slug'] ?? $this->itemName,
            'force' => isset($this->payload['force']) ? (bool) $this->payload['force'] : null,
        ], static fn ($v) => $v !== null && $v !== '');
    }

    /**
     * The item's async status; a failure keeps the reason its notification
     * gives, which the plugin/theme list shows on the failed row
     * (`async_message`), and any other status clears it.
     */
    private function mark(string $status, ?string $message = null): void
    {
        if ($this->itemType === null || $this->itemName === null || $this->itemAction === null) {
            return;
        }

        WordPressAsyncStatus::query()->updateOrCreate(
            ['application_id' => $this->applicationId, 'type' => $this->itemType, 'name' => $this->itemName],
            ['action' => $this->itemAction, 'status' => $status, 'message' => $status === WordPressAsyncStatus::FAILED ? $message : null],
        );
    }

    /**
     * The notification payload: the plugin/theme row in its **final** state,
     * read back from the Engine and shaped by the presenter, or the dispatch
     * payload for a core update.
     *
     * @return array<string, mixed>
     */
    private function payload(WordPressApi $api, Application $application, string $status, PluginPresenter $plugins, ThemePresenter $themes): array
    {
        if (! $this->hasItem()) {
            return $this->payload;
        }

        try {
            $row = $this->itemType === WordPressAsyncStatus::THEME
                ? $this->theme($api, $application)
                : $api->plugin($application->engineProject(), $this->itemName ?? '');
        } catch (\Throwable $e) {
            // Best effort: a failed read must not break the notification.
            report($e);
            $row = ['name' => $this->itemName];
        }

        return $this->itemType === WordPressAsyncStatus::THEME
            ? ['theme' => $themes->present($application, $row, $this->asyncStatus($status))]
            : ['plugin' => $plugins->present($application, $row, $this->asyncStatus($status))];
    }

    /**
     * The row without an Engine call – `failed()` runs after a framework error,
     * so it must not depend on the Engine answering.
     *
     * @return array<string, mixed>
     */
    private function presenterRow(Application $application, string $status): array
    {
        if (! $this->hasItem() || $this->itemName === null) {
            return [];
        }

        $row = ['name' => $this->itemName];
        $async = $this->asyncStatus($status);

        return $this->itemType === WordPressAsyncStatus::THEME
            ? ['theme' => app(ThemePresenter::class)->present($application, $row, $async)]
            : ['plugin' => app(PluginPresenter::class)->present($application, $row, $async)];
    }

    /**
     * Whether this job notifies about a sub-resource (plugin/theme) rather
     * than the project itself (core update).
     */
    private function hasItem(): bool
    {
        return $this->itemType === WordPressAsyncStatus::PLUGIN
            || $this->itemType === WordPressAsyncStatus::THEME;
    }

    /**
     * @return array<string, string>
     */
    private function asyncStatus(string $status): array
    {
        return $this->itemAction === null ? [] : [$this->itemAction => $status];
    }

    /**
     * @return array<string, mixed>
     */
    private function theme(WordPressApi $api, Application $application): array
    {
        foreach ($api->themes($application->engineProject()) as $theme) {
            if (($theme['name'] ?? null) === $this->itemName) {
                return $theme;
            }
        }

        return ['name' => $this->itemName];
    }

    private function engineMessage(EngineException|EngineValidationException|ProjectProtectedException|ValidationException $e): ?string
    {
        if ($e instanceof EngineException) {
            return EngineErrors::message($e);
        }

        $engineText = null;
        if ($e instanceof EngineValidationException) {
            $engineText = self::firstMessage($e->errors);
            $e = EngineErrors::validation($e);
        } elseif ($e instanceof ProjectProtectedException) {
            $e = ProtectedProject::refusal();
        }

        // The validation error messages, not the framework text.
        $message = self::firstMessage($e->errors());

        // A thrown refusal replaces Engine text that names a path as a whole.
        // This one is sent in a notification, so, as the deploy watcher does,
        // only the internal fragments are cut and WP-CLI's reason (such as the
        // WordPress version a plugin needs) reaches the user.
        if ($message === EngineText::SAFE_VALIDATION && $engineText !== null) {
            return EngineText::present($engineText);
        }

        return $message;
    }

    /**
     * @param  array<mixed>  $errors  field => messages
     */
    private static function firstMessage(array $errors): ?string
    {
        foreach ($errors as $fieldErrors) {
            foreach (Payload::strings($fieldErrors) as $message) {
                return $message;
            }
        }

        return null;
    }
}
