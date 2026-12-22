<?php

namespace PanelAlpha\ClientArea\Jobs\WordPress;

use PanelAlpha\ClientArea\Contracts\ChangesOutsideThePanel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Log;
use PanelAlpha\ClientArea\Contracts\ProjectLimits;
use PanelAlpha\ClientArea\Contracts\ServerTypes;
use PanelAlpha\ClientArea\Contracts\WordPressBlacklist;
use PanelAlpha\ClientArea\DiskLimits\DiskUse;
use PanelAlpha\ClientArea\Events\ClientAreaNotificationRequested;
use PanelAlpha\ClientArea\Events\WordPressSiteCreated;
use PanelAlpha\ClientArea\Hosting\DocumentRootResolver;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressInstall;
use PanelAlpha\ClientArea\Projects\FirstDeploy;
use PanelAlpha\ClientArea\Projects\ProjectWordPressDetails;
use PanelAlpha\ClientArea\Support\EngineErrors;
use PanelAlpha\ClientArea\Support\EngineText;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\Support\WordPressSlugs;
use PanelAlpha\ClientArea\Sync\ApplicationSynchronizer;
use PanelAlpha\EngineClient\Api\MysqlApi;
use PanelAlpha\EngineClient\Api\ProjectsApi;
use PanelAlpha\EngineClient\Api\TasksApi;
use PanelAlpha\EngineClient\Api\WordPressApi;
use PanelAlpha\EngineClient\EngineClient;
use PanelAlpha\EngineClient\EngineHealth;
use PanelAlpha\EngineClient\EngineProject;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineUnavailableException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;
use PanelAlpha\EngineClient\Exceptions\ProjectProtectedException;
use Throwable;

/**
 * Installs WordPress on a classic project:
 *
 * 1. wait until the project's create task (queued by the CA's domain step) and
 *    any other task of the project ended;
 * 2. `POST wp/core/download {locale?, version?, path?}` (a 409 – core files
 *    already there – is a retry finding its earlier download);
 * 3. `POST mysql/databases` (a generated name, or the advanced form's typed
 *    one – an existing database of that name is reused), `POST mysql/users`,
 *    `PUT mysql/privileges/{user}/{db} {privileges: ALL PRIVILEGES}`;
 * 4. `GET mysql/server-info` for the database host;
 * 5. `POST wp/config {dbname, dbuser, dbpass, dbhost, dbprefix, locale?, force}`;
 * 6. `POST wp/core/install {url, title, admin_user, admin_email,
 *    admin_password, skip_email: true}`;
 * 7. `PUT wp/language {language}` for a non-default locale;
 * 8. best effort: install and activate the chosen theme, unless the plan
 *    forbids it ({@see WordPressBlacklist}).
 *
 * A WP Cloud site comes with WordPress installed, so steps 2-6 do not run
 * there: the form is applied to that site ({@see setUpShippedSite()}).
 *
 * Every step is synchronous and the Engine rolls nothing back, so a failure
 * after step 3 drops the database and the user this run created; the install
 * is marked failed with the Engine's message and `installation_failed` is
 * sent, and retry-install re-runs it. A server that did not answer in time
 * (a busy control panel) is not a failure of the install:
 * the run is rolled back the same way and queued again a few minutes later
 * ({@see SERVER_RETRY_DELAYS}), the install staying `in_progress`; only once
 * those runs found no answer either is it failed. An Engine whose update
 * replaces its code refuses every call for a few minutes: the run is rolled
 * back and queued again every {@see ENGINE_UPDATE_RETRY_SECONDS} while the
 * update may last, without using up those runs. On success the mirror is
 * refreshed, the type re-probed, {@see WordPressSiteCreated} fired and
 * `installation_finished` sent. Runs on the `installs` queue; a run cut off
 * by a stopped worker runs again from the start, any exception fails it once.
 */
final class InstallWordPressJob implements ShouldQueue, ChangesOutsideThePanel
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Every panel update restarts the workers, and a run they cut off must run again. */
    public int $tries = 3;

    public int $maxExceptions = 1;

    /** The long worker allows 1800 s; the connection's retry_after (1900 s) must stay above it. */
    public int $timeout = 1750;

    public bool $failOnTimeout = true;

    /** Run only the steps after a finished install, which a stopped worker cut off. */
    public bool $finishing = false;

    /**
     * The long queue: the jobs that follow an install (connector sync, plan
     * steps, onboarding solution, staging steps) name it through this constant
     * and stay on the one long worker.
     */
    public const QUEUE = 'long';

    /** This job's own queue, served by the install workers (`queue-worker-installs`). */
    public const INSTALLS_QUEUE = 'installs';

    public const CONNECTION = 'database-long';

    public const FINISHED_TYPE = 'user.instance.installation_finished';

    public const FAILED_TYPE = 'user.instance.installation_failed';

    /** WP-CLI downloads and installs can take minutes; the default 30 s would fail them. */
    public const ENGINE_TIMEOUT_SECONDS = 600;

    /** How long the project's create task may still run before the install gives up. */
    public const CREATE_WAIT_SECONDS = 900;

    public const POLL_SECONDS = 5;

    /** An Engine restart takes about 15 s. */
    public const ENGINE_RESTART_RETRY_SECONDS = 30;

    public const STILL_CREATING = 'The project is still being created. Try the installation again in a few minutes.';

    /**
     * The create task cannot be waited for while the server does not answer:
     * the install says so at once instead of after {@see CREATE_WAIT_SECONDS}.
     */
    public const SERVER_NOT_ANSWERING = 'The server this project runs on does not answer, so the installation could not finish. Try it again once the server answers.';

    /** How often a new WP Cloud site is asked whether its WordPress answers: five minutes in all. */
    private const int SITE_POLLS = 60;

    public const string SITE_NOT_READY = 'The new site does not answer yet. Try the installation again in a few minutes.';

    /** The administrator every WP Cloud site is made with (1.x `createSite`). */
    private const string SHIPPED_ADMIN = 'admin';

    private const string DEFAULT_THEME = 'twentytwentyfive';

    public const GENERIC_FAILURE = 'The WordPress installation did not finish.';

    /** The install's params key with the database and user the running attempt created. */
    public const string CREATED = 'created_by_run';

    /** The install's params key with the databases and users earlier runs left that the Engine has not dropped yet. */
    public const string TO_DROP = 'left_to_drop';

    /** The install's params key with how many runs were queued again because the server did not answer. */
    public const string SERVER_RETRIES = 'server_retries';

    /** The install's params key with how many runs were queued again because the Engine was being updated. */
    public const string ENGINE_UPDATE_RETRIES = 'engine_update_retries';

    /** Engine: core/public/engine-updating.php:16 (`ENGINE_UPDATING_RETRY_SECONDS`, its `Retry-After`) */
    public const int ENGINE_UPDATE_RETRY_SECONDS = 30;

    /** Engine: core/public/engine-updating.php:14 (`ENGINE_UPDATING_SECONDS`: the longest the Engine refuses while updating) */
    public const int ENGINE_UPDATE_MAX_SECONDS = 1800;

    /**
     * How long after a run the server did not answer the next run starts, one
     * entry per run queued again: a control panel that is busy creating the
     * account (or an Engine that restarts) answers again within minutes.
     *
     * @var list<int>
     */
    public const array SERVER_RETRY_DELAYS = [60, 300];

    /**
     * Free space an install needs inside the project's disk limit: the archive
     * (~35 MB), WP-CLI's temporary copy (~117 MB) and the unpacked files
     * (~117 MB) at the same time, with some room left (the Engine measured a
     * peak of about 383 MB).
     */
    public const MIN_FREE_DISK_BYTES = 400 * 1024 * 1024;

    public const NOT_ENOUGH_DISK = 'The project has %d MB of free disk space within its limit, and a WordPress installation needs about 400 MB. Raise the project\'s disk space limit and try the installation again.';

    /**
     * The download and unpack take well under a minute; one that runs for
     * minutes is stuck (a full disk quota stalls the unpack on the Engine),
     * and the install worker must not wait for it up to the job's timeout.
     */
    public const CORE_DOWNLOAD_TIMEOUT_SECONDS = 300;

    public const CORE_DOWNLOAD_STUCK = 'Downloading and unpacking WordPress did not finish within 5 minutes. Check that the project has enough free disk space (about 400 MB) and try the installation again.';

    public function __construct(public readonly int $applicationId)
    {
        $this->onQueue(self::INSTALLS_QUEUE);
        $this->onConnection(self::CONNECTION);
    }

    public function handle(ApplicationSynchronizer $synchronizer, DocumentRootResolver $documentRoots): void
    {
        $application = Application::query()->find($this->applicationId);
        $install = $application?->wordpressInstall;
        if ($this->finishing) {
            if ($application !== null && $install?->status === WordPressInstall::FINISHED) {
                $this->finish($application, $synchronizer);
            }

            return;
        }
        if ($application !== null && $install?->status === WordPressInstall::FINISHED && $this->attempts() > 1) {
            // An earlier run of this job installed WordPress and was cut off before the steps after it.
            $this->finish($application, $synchronizer);

            return;
        }
        if ($application === null || $install === null || $install->status !== WordPressInstall::IN_PROGRESS) {
            return;
        }

        /** @var array{database?: string, user?: string} $created */
        $created = [];

        try {
            $waiting = $this->waitForCreate($application);
            if ($waiting === self::SERVER_NOT_ANSWERING && $this->retryLater($application, $install)) {
                return;
            }
            if ($waiting !== null) {
                $this->fail($application, $install, $waiting);

                return;
            }
            // Installed over a create that broke off, the project would keep that
            // failure for good: a finished install has no retry, a failed one
            // sets the project up again first.
            $broken = $this->shipsWordPress($application) ? null : FirstDeploy::failure($application);
            if ($broken !== null) {
                $this->fail($application, $install, $broken === '' ? self::GENERIC_FAILURE : $broken);

                return;
            }
            $tooSmall = self::notEnoughDisk($application);
            if ($tooSmall !== null) {
                $this->fail($application, $install, $tooSmall);

                return;
            }
            if ($this->shipsWordPress($application)) {
                $this->setUpShippedSite($application, $install);
            } else {
                $this->install($application, $install, $documentRoots, $created);
            }
        } catch (EngineException|EngineValidationException|ProjectProtectedException $e) {
            if ($this->runAgainAfterEngineRestart($e)) {
                return;
            }
            $this->rollback($application, $install, $created);
            if (self::engineUpdating($e) && $this->retryAfterEngineUpdate($application, $install)) {
                return;
            }
            if (self::notAnswered($e) && $this->retryLater($application, $install)) {
                return;
            }
            $this->fail($application, $install, self::engineFailure($e));

            return;
        } catch (InstallStuckException $e) {
            if ($this->runAgainAfterEngineRestart($e->getPrevious())) {
                return;
            }
            $this->rollback($application, $install, $created);
            if ($e->getMessage() === self::SERVER_NOT_ANSWERING && ! self::cutOffByRestart($e->getPrevious())
                && $this->retryLater($application, $install)) {
                return;
            }
            $this->fail($application, $install, $e->getMessage());

            return;
        }

        $this->installTheme($application, $install);

        // The steps after WordPress itself are best effort, so check that the
        // Engine still has the project before reporting it installed. A WP
        // Cloud site is not an Engine project, so it is not asked.
        $gone = $this->shipsWordPress($application) ? null : self::projectGone($application);
        if ($gone !== null) {
            $this->fail($application, $install, $gone);

            return;
        }

        // The version is read while the install still runs: the project leaves
        // `pending` with `installation: finished`, and must not read `active`
        // with no WordPress version for the seconds this read takes.
        $application->forceFill(['type' => Application::TYPE_WORDPRESS])->save();
        app(ProjectWordPressDetails::class)->refresh($application);

        // The form is not needed any more; keep no admin password at rest.
        $params = $install->params;
        unset($params['admin_password'], $params[self::CREATED], $params[self::SERVER_RETRIES], $params[self::ENGINE_UPDATE_RETRIES]);
        $install->update(['status' => WordPressInstall::FINISHED, 'error' => null, 'params' => $params]);
        $this->finish($application, $synchronizer, factsRead: true);
    }

    /**
     * Everything after the install itself; each step may run again, so a job
     * a worker stop cut off here is queued once more ({@see failed()}).
     */
    private function finish(Application $application, ApplicationSynchronizer $synchronizer, bool $factsRead = false): void
    {
        $application->forceFill(['type' => Application::TYPE_WORDPRESS])->save();
        // The Installation card reads the version from this cache, so the CA's
        // reload after the notification already finds it. A run cut off after
        // the install reads it before the project leaves `pending`, as the
        // install does.
        if (! $factsRead) {
            app(ProjectWordPressDetails::class)->refresh($application);
        }
        // With `installation: finished`, not after the Engine calls below.
        $synchronizer->settleInstalled($application);

        try {
            $synchronizer->sync($application->engine_id);
        } catch (EngineException $e) {
            report($e);
        }

        $application->refresh();
        $siteCreated = new WordPressSiteCreated($application, WordPressSiteCreated::INSTALL, self::FINISHED_TYPE);
        event($siteCreated);
        if (! $siteCreated->finishedNotificationHeld()) {
            ClientAreaNotificationRequested::dispatch($application, self::FINISHED_TYPE, includeInstance: true);
        }
    }

    /**
     * Safety net: any unexpected exception (a timeout, a worker crash) still
     * ends the CA spinner. An Engine failure keeps the Engine's text; anything
     * else shows the generic text, and the real reason goes to the log.
     */
    public function failed(?Throwable $exception = null): void
    {
        $application = Application::query()->find($this->applicationId);
        $install = $application?->wordpressInstall;
        if ($application !== null && $install?->status === WordPressInstall::FINISHED && ! $this->finishing) {
            // WordPress is installed; the notifications and the sync still have to run.
            Log::warning('WordPress installation: the steps after the install are queued again', [
                'application_id' => $application->id,
                'exception' => $exception !== null ? $exception::class : null,
            ]);
            $resume = new self($application->id);
            $resume->finishing = true;
            dispatch($resume);

            return;
        }
        if ($application === null || $install === null || $install->status !== WordPressInstall::IN_PROGRESS) {
            return;
        }

        if ($exception !== null) {
            Log::warning('WordPress installation failed', [
                'application_id' => $application->id,
                'exception' => $exception::class,
                'error' => $exception->getMessage(),
            ]);
        }

        $this->fail($application, $install, $exception instanceof EngineException
            ? EngineErrors::message($exception)
            : self::GENERIC_FAILURE);
    }

    /**
     * @param  array{database?: string, user?: string}  $created
     */
    private function install(Application $application, WordPressInstall $install, DocumentRootResolver $documentRoots, array &$created): void
    {
        $engine = $application->engine()->withTimeout(self::ENGINE_TIMEOUT_SECONDS);
        $project = $application->engineProject();
        $wordpress = new WordPressApi($engine);
        $mysql = new MysqlApi($engine);
        $params = $install->params;
        $locale = Payload::nullableString($params['locale'] ?? null);

        // The Engine refuses to drop what wp-config.php names, and a run cut off
        // after writing it names its own pair, so they go once this run's config is in.
        $leftovers = self::takeOverLeftovers($install);

        $dir = Payload::string($params['dir'] ?? '');
        // The Engine's `path` is the absolute WP-CLI --path (`WpCli::resolvePath`);
        // omitted, it is the main domain's document root.
        $path = $dir === ''
            ? []
            : ['path' => '/home/'.$application->engine_username.'/'.trim($documentRoots->documentRoot($application), '/').'/'.$dir];

        try {
            (new WordPressApi($application->engine()->withTimeout(self::CORE_DOWNLOAD_TIMEOUT_SECONDS)))->coreDownload($project, array_filter([
                'locale' => $locale,
                'version' => Payload::nullableString($params['version'] ?? null),
            ]) + $path);
        } catch (EngineRequestException $e) {
            // A retry finds the core files of its earlier run (never --force).
            if ($e->engineStatus !== 409) {
                throw $e;
            }
        } catch (EngineUnavailableException $e) {
            report($e);
            // Only a download that ran out its time is stuck; one whose
            // connection the Engine dropped (a reboot mid-download) is not.
            throw new InstallStuckException($e->answeredTooSlowly() || str_contains($e->getMessage(), 'cURL error 28')
                ? self::CORE_DOWNLOAD_STUCK
                : self::SERVER_NOT_ANSWERING, previous: $e);
        }

        // The Engine prefixes both names with `<username>_` (MySQL user ≤ 32).
        $name = 'wp'.Str::lower(Str::random(6));
        $database = $this->typedDatabase($mysql, $application, Payload::nullableString($params['db_name'] ?? null));
        if ($database === null) {
            $typed = Payload::nullableString($params['db_name'] ?? null);
            $dbName = $typed === null || $typed === '' ? $name : $typed;
            $database = Payload::nullableString($mysql->createDatabase($project, $dbName)->json('data.database'))
                ?? self::prefixed($application, $dbName);
            $created['database'] = $database;
            self::remember($install, $created);
        } elseif (in_array($database, array_column($leftovers, 'database'), true)) {
            // A cut-off run created the typed database, so it is this run's now and stays.
            foreach ($leftovers as $i => $pair) {
                if (($pair['database'] ?? null) === $database) {
                    unset($leftovers[$i]['database']);
                }
            }
            $leftovers = self::pairs($leftovers);
            $created['database'] = $database;
            self::record($install, $created, $leftovers);
        }

        $password = Str::password(24, symbols: false);
        $user = Payload::nullableString($mysql->createUser($project, $name, $password)->json('data.user'))
            ?? $application->engine_username.'_'.$name;
        $created['user'] = $user;
        self::remember($install, $created);

        $mysql->updatePrivileges($project, $user, $database, 'ALL PRIVILEGES');
        $host = Payload::nullableString($mysql->serverInfo($project)['host'] ?? null);

        $wordpress->createConfig($project, array_filter([
            'dbname' => $database,
            'dbuser' => $user,
            'dbpass' => $password,
            'dbhost' => $host,
            'dbprefix' => Payload::nullableString($params['db_prefix'] ?? null),
            'locale' => $locale,
        ]) + ['force' => true] + $path);

        self::record($install, null, array_values(array_filter(array_map(
            fn (array $pair): array => $this->drop($application, $pair),
            $leftovers,
        ))));

        $wordpress->coreInstall($project, [
            'url' => Payload::string($params['url'] ?? ''),
            'title' => Payload::string($params['title'] ?? ''),
            'admin_user' => Payload::string($params['admin_user'] ?? ''),
            'admin_email' => Payload::string($params['admin_email'] ?? ''),
            'admin_password' => Payload::string($params['admin_password'] ?? ''),
            'skip_email' => true,
        ] + $path);

        if ($locale !== null) {
            $wordpress->setLanguage($project, ['language' => $locale] + $path);
        }
    }

    /**
     * An Engine restart drops the calls in flight while the work they started
     * may still finish there, so the install is queued again instead of failed;
     * the next run takes over what this one created, as after a worker stop.
     */
    private function runAgainAfterEngineRestart(?Throwable $e): bool
    {
        if (! self::cutOffByRestart($e)) {
            return false;
        }
        if ($this->job === null || $this->job instanceof SyncJob || $this->attempts() >= $this->tries) {
            return false;
        }

        Log::warning('WordPress installation: the Engine dropped the connection, the install runs again', [
            'application_id' => $this->applicationId,
            'error' => $e?->getMessage(),
        ]);
        $this->release(self::ENGINE_RESTART_RETRY_SECONDS);

        return true;
    }

    /**
     * The connection dropped while the call ran (an Engine restart), not a
     * call that took too long.
     */
    private static function cutOffByRestart(?Throwable $e): bool
    {
        return $e instanceof EngineUnavailableException && $e->transport
            && ! $e->answeredTooSlowly() && ! str_contains($e->getMessage(), 'cURL error 28');
    }

    /**
     * The server did not answer the call in time, or answered that it cannot
     * now: the Engine (or the control panel behind it) was not reached, timed
     * out, or answered 503/504. A refusal or an Engine error (any other 5xx)
     * is the install's answer and is not tried again; a dropped connection
     * is {@see runAgainAfterEngineRestart()}'s, with its own tries.
     */
    private static function notAnswered(Throwable $e): bool
    {
        if (self::cutOffByRestart($e)) {
            return false;
        }

        return $e instanceof EngineUnavailableException
            || ($e instanceof EngineRequestException && in_array($e->engineStatus, [503, 504], true));
    }

    /**
     * Queue this install again after {@see SERVER_RETRY_DELAYS}, the install
     * staying `in_progress`; false once every delay was used, and the caller
     * fails it.
     */
    private function retryLater(Application $application, WordPressInstall $install): bool
    {
        $done = Payload::int($install->params[self::SERVER_RETRIES] ?? null) ?? 0;
        $delay = self::SERVER_RETRY_DELAYS[$done] ?? null;
        if ($delay === null) {
            return false;
        }
        self::queueAgain($application, $install, self::SERVER_RETRIES, $delay, 'the server did not answer');

        return true;
    }

    private static function engineUpdating(Throwable $e): bool
    {
        return $e instanceof EngineRequestException && $e->engineIsUpdating();
    }

    /**
     * Queue this install again once the Engine answers after its update
     * (its `Retry-After`), the install staying `in_progress`; false once the
     * Engine has refused for longer than an update holds its API, and the
     * caller takes it as a server that does not answer.
     */
    private function retryAfterEngineUpdate(Application $application, WordPressInstall $install): bool
    {
        $done = Payload::int($install->params[self::ENGINE_UPDATE_RETRIES] ?? null) ?? 0;
        if ($done * self::ENGINE_UPDATE_RETRY_SECONDS >= self::ENGINE_UPDATE_MAX_SECONDS) {
            return false;
        }
        self::queueAgain($application, $install, self::ENGINE_UPDATE_RETRIES, self::ENGINE_UPDATE_RETRY_SECONDS, 'the Engine is being updated');

        return true;
    }

    /**
     * Count one more run under the install's `$counter` and queue it after
     * `$delay` seconds.
     */
    private static function queueAgain(Application $application, WordPressInstall $install, string $counter, int $delay, string $reason): void
    {
        $params = $install->params;
        $done = Payload::int($params[$counter] ?? null) ?? 0;
        $params[$counter] = $done + 1;
        $install->update(['params' => $params]);
        Log::warning("WordPress installation: {$reason}, the install runs again later", [
            'application_id' => $application->id,
            'run' => $done + 2,
            'delay_seconds' => $delay,
        ]);
        self::dispatch($application->id)->delay($delay);
    }

    /**
     * Keeps what this run created on the install, so a run after a worker stop
     * can drop it.
     *
     * @param  array{database?: string, user?: string}  $created
     */
    private static function remember(WordPressInstall $install, array $created): void
    {
        self::record($install, $created, null);
    }

    /**
     * One write, so a stop between the two keys never loses a name.
     *
     * @param  array{database?: string, user?: string}|null  $created  null: unchanged
     * @param  list<array{database?: string, user?: string}>|null  $toDrop  null: unchanged
     */
    private static function record(WordPressInstall $install, ?array $created, ?array $toDrop): void
    {
        $params = $install->params;
        foreach ([self::CREATED => $created, self::TO_DROP => $toDrop] as $key => $value) {
            if ($value === null) {
                continue;
            }
            if ($value === []) {
                unset($params[$key]);
            } else {
                $params[$key] = $value;
            }
        }
        if ($params !== $install->params) {
            $install->update(['params' => $params]);
        }
    }

    /**
     * Moves what a cut-off run created to the pairs still to drop.
     *
     * @return list<array{database?: string, user?: string}>
     */
    private static function takeOverLeftovers(WordPressInstall $install): array
    {
        $pending = self::pairs($install->params[self::TO_DROP] ?? null);
        if (! array_key_exists(self::CREATED, $install->params)) {
            return $pending;
        }
        $created = self::pair($install->params[self::CREATED]);
        if ($created !== []) {
            $pending[] = $created;
        }
        self::record($install, [], $pending);

        return $pending;
    }

    /**
     * @return array{database?: string, user?: string}
     */
    private static function pair(mixed $value): array
    {
        $value = Payload::object($value);

        return array_filter([
            'database' => Payload::nullableString($value['database'] ?? null),
            'user' => Payload::nullableString($value['user'] ?? null),
        ], static fn (?string $name): bool => $name !== null && $name !== '');
    }

    /**
     * @return list<array{database?: string, user?: string}>
     */
    private static function pairs(mixed $value): array
    {
        return array_values(array_filter(array_map(self::pair(...), is_array($value) ? $value : [])));
    }

    private function shipsWordPress(Application $application): bool
    {
        return app(ServerTypes::class)->ofServer($application->engine_id) === ServerTypes::WP_CLOUD;
    }

    /**
     * The form's administrator, title, address and language on a site that
     * already has WordPress. Every step may run again, so a retry finishes a
     * site left half done.
     */
    private function setUpShippedSite(Application $application, WordPressInstall $install): void
    {
        // A WP Cloud site has one WordPress, at its root.
        $install->update(['params' => ['dir' => ''] + $install->params]);
        $params = $install->params;
        $project = $application->engineProject();
        $wordpress = new WordPressApi($application->engine()->withTimeout(self::ENGINE_TIMEOUT_SECONDS));

        $this->waitForShippedSite($wordpress, $project);
        $this->setAdministrator($wordpress, $project, $params, (string) $application->domain);

        $url = Str::before(Payload::string($params['url'] ?? ''), '://').'://'.$application->domain;
        foreach (['blogname' => Payload::string($params['title'] ?? ''), 'siteurl' => $url, 'home' => $url] as $option => $value) {
            self::bestEffort(static fn () => $wordpress->setOption($project, $option, ['value' => $value]));
        }
        $locale = Payload::nullableString($params['locale'] ?? null);
        if ($locale !== null) {
            self::bestEffort(static fn () => $wordpress->setLanguage($project, ['language' => $locale]));
        }
    }

    /** WP Cloud reports a site as made before its SSH and WP-CLI always answer. */
    private function waitForShippedSite(WordPressApi $wordpress, EngineProject $project): void
    {
        for ($poll = 1; ; $poll++) {
            $failure = null;
            try {
                if (($wordpress->core($project)['installed'] ?? false) === true) {
                    return;
                }
            } catch (EngineException|EngineValidationException $e) {
                $failure = $e;
            }
            if ($poll >= self::SITE_POLLS) {
                throw $failure ?? new InstallStuckException(self::SITE_NOT_READY);
            }
            Sleep::sleep(self::POLL_SECONDS);
        }
    }

    /**
     * The site is made before the form is filled in, so its `admin` gets the
     * form's password and e-mail, or gives way to the form's own login.
     *
     * @param  array<string, mixed>  $params
     */
    private function setAdministrator(WordPressApi $wordpress, EngineProject $project, array $params, string $domain): void
    {
        $login = Payload::string($params['admin_user'] ?? '');
        $email = Payload::string($params['admin_email'] ?? '');
        $password = '--user_pass='.Payload::string($params['admin_password'] ?? '');
        $logins = array_map('trim', explode("\n", self::wpCli($wordpress, $project, ['user', 'list', '--field=user_login'])));
        $replaced = $login !== self::SHIPPED_ADMIN && in_array(self::SHIPPED_ADMIN, $logins, true);

        if (in_array($login, $logins, true)) {
            self::wpCli($wordpress, $project, ['user', 'update', $login, '--user_email='.$email, $password, '--role=administrator', '--skip-email']);
        } else {
            if ($replaced) {
                // Two users cannot share an e-mail address.
                self::wpCli($wordpress, $project, ['user', 'update', self::SHIPPED_ADMIN, '--user_email='.Str::lower(Str::random(12)).'@'.$domain, '--skip-email']);
            }
            self::wpCli($wordpress, $project, ['user', 'create', $login, $email, $password, '--role=administrator']);
        }
        if ($replaced) {
            self::bestEffort(static function () use ($wordpress, $project, $login): void {
                $id = trim(self::wpCli($wordpress, $project, ['user', 'get', $login, '--field=ID']));
                self::wpCli($wordpress, $project, ['user', 'delete', self::SHIPPED_ADMIN, '--reassign='.$id, '--yes']);
            });
        }
    }

    /**
     * @param  list<string>  $args
     */
    private static function wpCli(WordPressApi $wordpress, EngineProject $project, array $args): string
    {
        $answer = $wordpress->command($project, $args);
        if (Payload::int($answer['exit_code'] ?? null) !== 0) {
            throw new InstallStuckException(trim(Payload::string($answer['stderr'] ?? null)) ?: self::GENERIC_FAILURE);
        }

        return Payload::string($answer['stdout'] ?? null);
    }

    /**
     * @param  callable(): mixed  $step
     */
    private static function bestEffort(callable $step): void
    {
        try {
            $step();
        } catch (EngineException|EngineValidationException|ProjectProtectedException|InstallStuckException $e) {
            report($e);
        }
    }

    /**
     * A WP Cloud site comes without any theme, and its front page is empty:
     * the theme to install, null when one is active.
     */
    private static function missingTheme(Application $application): ?string
    {
        try {
            $themes = (new WordPressApi($application->engine()->withTimeout(self::ENGINE_TIMEOUT_SECONDS)))->themes($application->engineProject());
        } catch (EngineException|EngineValidationException $e) {
            report($e);

            return null;
        }

        return in_array('active', array_column($themes, 'status'), true) ? null : self::DEFAULT_THEME;
    }

    /**
     * The reason to stop before anything is written when the project's disk
     * limit leaves too little room for the install. The limit is the
     * Engine's measured one (`disk`), else the configured one the sync
     * mirrors (`config.disk_space_limit`, MB), else the plan's ceiling: a
     * brand-new project has no mirrored figures yet, and its limit is the
     * plan's (#403). Without any limit nothing is decided.
     */
    private static function notEnoughDisk(Application $application): ?string
    {
        $payload = is_array($application->engine_payload) ? $application->engine_payload : [];
        $disk = DiskUse::of($application);
        $limit = $disk?->limitBytes !== null && $disk->limitBytes > 0 ? $disk->limitBytes : null;
        if ($limit === null) {
            $megabytes = Payload::int(Payload::object($payload['config'] ?? null)['disk_space_limit'] ?? null);
            if ($megabytes === null || $megabytes <= 0) {
                $ceiling = app(ProjectLimits::class)->ceilings($application)['disk_space_limit'] ?? null;
                $megabytes = is_numeric($ceiling) ? (int) $ceiling : null;
            }
            $limit = $megabytes !== null && $megabytes > 0 ? $megabytes * 1024 * 1024 : null;
        }
        if ($limit === null) {
            return null;
        }

        $free = max(0, $limit - ($disk === null ? 0 : $disk->usageBytes));

        return $free < self::MIN_FREE_DISK_BYTES
            ? sprintf(self::NOT_ENOUGH_DISK, intdiv($free, 1024 * 1024))
            : null;
    }

    /**
     * The advanced form's typed database name (with the account prefix) when
     * the project already has that database, as the old panel reused it. A
     * reused database is not this run's, so the rollback never drops it.
     * Null: create one.
     */
    private function typedDatabase(MysqlApi $mysql, Application $application, ?string $typed): ?string
    {
        if ($typed === null || $typed === '') {
            return null;
        }

        $database = self::prefixed($application, $typed);
        foreach ($mysql->databases($application->engineProject()) as $row) {
            if (Payload::nullableString($row['database'] ?? null) === $database) {
                return $database;
            }
        }

        return null;
    }

    /**
     * The Engine's `<username>_` prefix, unless the name carries it
     * (`DatabaseController::store`).
     */
    private static function prefixed(Application $application, string $name): string
    {
        $prefix = $application->engine_username.'_';

        return str_starts_with($name, $prefix) ? $name : $prefix.$name;
    }

    /**
     * Wait until no task of the project is queued or running: the domain step
     * answered before the Engine finished creating it. An Engine hiccup only
     * delays the next poll, but a server that stops answering fails the install
     * with that reason instead of waiting out the whole budget.
     *
     * @return string|null the reason the wait ended without the project, null once it is ready
     */
    private function waitForCreate(Application $application): ?string
    {
        $deadline = now()->getTimestamp() + self::CREATE_WAIT_SECONDS;
        $api = new TasksApi($application->engine());
        $health = app(EngineHealth::class);

        while (true) {
            try {
                $active = $api->list([
                    'username' => (string) $application->engine_username,
                    'status' => 'active',
                    'scope' => 'all',
                    'per_page' => 1,
                ]);
                if ($active['total'] === 0) {
                    return null;
                }
            } catch (EngineUnavailableException $e) {
                report($e);
                if ($health->isDown((int) $application->engine_id)) {
                    return self::SERVER_NOT_ANSWERING;
                }
            }

            if (now()->getTimestamp() >= $deadline) {
                return self::STILL_CREATING;
            }
            Sleep::sleep(self::POLL_SECONDS);
        }
    }

    /**
     * Best effort, as in the old panel: a theme that fails leaves a working
     * site with the default theme. A theme the plan does not allow is left out.
     */
    private function installTheme(Application $application, WordPressInstall $install): void
    {
        $theme = Payload::nullableString($install->params['theme'] ?? null);
        if (($theme === null || $theme === '') && $this->shipsWordPress($application)) {
            $theme = self::missingTheme($application);
        }
        if ($theme === null || $theme === '') {
            return;
        }

        if (WordPressSlugs::listed($theme, app(WordPressBlacklist::class)->themesNotToInstall($application))) {
            Log::info('The plan does not let the "'.$theme.'" theme be installed.', ['application_id' => $application->id]);

            return;
        }

        try {
            $api = new WordPressApi($application->engine()->withTimeout(self::ENGINE_TIMEOUT_SECONDS), $application->wordpressInstallPath());
            $api->installTheme($application->engineProject(), ['slug' => $theme]);
            $api->activateTheme($application->engineProject(), $theme);
        } catch (EngineException|EngineValidationException|ProjectProtectedException $e) {
            report($e);
        }
    }

    /**
     * Drops what this run created; what the Engine keeps (it refuses the pair
     * wp-config.php names) stays recorded for the next run.
     *
     * @param  array{database?: string, user?: string}  $created
     */
    private function rollback(Application $application, WordPressInstall $install, array $created): void
    {
        $left = $this->drop($application, $created);
        $pending = self::pairs($install->params[self::TO_DROP] ?? null);
        self::record($install, [], $left === [] ? $pending : [...$pending, $left]);
    }

    /**
     * A failure here, unreachable Engine included, is logged, never thrown, so
     * the install's own failure reason is kept.
     *
     * @param  array{database?: string, user?: string}  $pair
     * @return array{database?: string, user?: string} what the Engine still has
     */
    private function drop(Application $application, array $pair): array
    {
        if ($pair === []) {
            return [];
        }

        try {
            $api = new MysqlApi($application->engine());
            $project = $application->engineProject();
        } catch (Throwable $e) {
            self::notDropped($application, $pair, $e);

            return $pair;
        }

        foreach (['user', 'database'] as $kind) {
            if (! isset($pair[$kind])) {
                continue;
            }
            try {
                $kind === 'user'
                    ? $api->deleteUser($project, $pair[$kind])
                    : $api->deleteDatabase($project, $pair[$kind]);
                unset($pair[$kind]);
            } catch (Throwable $e) {
                if ($e instanceof EngineRequestException && $e->engineStatus === 404) {
                    unset($pair[$kind]);

                    continue;
                }
                self::notDropped($application, [$kind => $pair[$kind]], $e);
            }
        }

        return $pair;
    }

    /**
     * @param  array{database?: string, user?: string}  $pair
     */
    private static function notDropped(Application $application, array $pair, Throwable $e): void
    {
        Log::warning('WordPress installation: the Engine did not drop a database or MySQL user, it stays recorded on the install', [
            'application_id' => $application->id,
            'error' => $e->getMessage(),
        ] + $pair);
    }

    /**
     * The Engine's refusal when it no longer has the project, else null. Only
     * its 404 proves that; any other answer (an Engine hiccup) leaves the
     * finished install alone.
     */
    private static function projectGone(Application $application): ?string
    {
        try {
            (new ProjectsApi($application->engine()))->show($application->engineProject());
        } catch (EngineRequestException $e) {
            return $e->engineStatus === 404 ? EngineErrors::message($e) : null;
        } catch (Throwable $e) {
            report($e);
        }

        return null;
    }

    /**
     * A refusal answered to the Client Area hides an Engine text that names a
     * path as a whole. This one is the install's stored failure, so only the
     * internal fragments are cut and the Engine's reason stays readable.
     */
    private static function engineFailure(EngineException|EngineValidationException|ProjectProtectedException $e): string
    {
        $message = EngineErrors::message($e);
        if (! $e instanceof EngineValidationException || $message !== EngineText::SAFE_VALIDATION) {
            return $message;
        }
        foreach ($e->errors as $messages) {
            foreach (Payload::strings($messages) as $text) {
                return EngineText::present($text);
            }
        }

        return $message;
    }

    private function fail(Application $application, WordPressInstall $install, string $message): void
    {
        $install->update(['status' => WordPressInstall::FAILED, 'error' => $message]);
        self::syncAfterFailure($application);
        ClientAreaNotificationRequested::dispatch($application->refresh(), self::FAILED_TYPE, message: $message, isError: true, includeInstance: true);
    }

    /**
     * The install no longer holds the row `pending`: the sync gives it the
     * Engine's status now (a project whose account a control panel refused
     * reads `failed`), not the next scheduled sync a minute or more later. A
     * failed read leaves that to the next sync.
     */
    public static function syncAfterFailure(Application $application): void
    {
        try {
            app(ApplicationSynchronizer::class)->sync((int) $application->engine_id);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
