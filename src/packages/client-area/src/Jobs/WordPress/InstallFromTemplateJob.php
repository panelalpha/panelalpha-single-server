<?php

namespace PanelAlpha\ClientArea\Jobs\WordPress;

use PanelAlpha\ClientArea\Contracts\ChangesOutsideThePanel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use PanelAlpha\ClientArea\Events\ClientAreaNotificationRequested;
use PanelAlpha\ClientArea\Events\WordPressSiteCreated;
use PanelAlpha\ClientArea\Jobs\EnginePoll;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressInstall;
use PanelAlpha\ClientArea\Projects\ProjectWordPressDetails;
use PanelAlpha\ClientArea\Projects\TemplateAdministrator;
use PanelAlpha\ClientArea\Projects\TemplateInstallFailure;
use PanelAlpha\ClientArea\Support\EngineErrors;
use PanelAlpha\ClientArea\Support\EngineText;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\Sync\ApplicationSynchronizer;
use PanelAlpha\EngineClient\Api\ProjectsApi;
use PanelAlpha\EngineClient\Api\WordPressApi;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineUnavailableException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;
use PanelAlpha\EngineClient\Exceptions\ProjectProtectedException;
use PanelAlpha\EngineClient\Support\TaskOutcome;
use Throwable;

/**
 * The onboarding's WordPress site made from the plan's project template: the
 * project the domain step created is filled with a copy of the template's
 * frozen copy (`PUT /projects/{u}/source` with a `project` source), then the
 * `FillProject` task is followed. The project keeps its id, so the CA's
 * spinner ends on it with `installation_finished` / `installation_failed`. A
 * copied WordPress carries the template's users only, so the install form's
 * administrator is given to one of them, or made ({@see TemplateAdministrator}),
 * and the site gets the form's title.
 *
 * A template in the template store is restored by the Engine instead (a
 * `template` source), with the customer's administrator; the finished task
 * names the login the Engine gave them. The same job follows a new project
 * made from a template: a failed one stays on the Engine with its error,
 * ready to delete.
 *
 * The attach is retried while the Engine answers busy (the project's create
 * may still run, or another onboarding copies the same template). A failed
 * task leaves the project empty again, so retry-install can run it again.
 * Each step is its own short job (`$taskId` null: attach; else poll), capped
 * at `WALL_CLOCK_SECONDS`.
 */
final class InstallFromTemplateJob implements ShouldQueue, ChangesOutsideThePanel
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    /** Run only the steps after a finished install, which a stopped worker cut off. */
    public bool $finishing = false;

    public const QUEUE = 'engine-tasks';

    public const WALL_CLOCK_SECONDS = 3600;

    public const POLL_SECONDS = 3;

    private const BUSY_SECONDS = 10;

    /** How often an unreachable Engine is asked again to set the copied site's administrator. */
    private const ADMINISTRATOR_ATTEMPTS = 5;

    public const TIMED_OUT = 'The site was not copied from the template in time.';

    public function __construct(
        public readonly int $applicationId,
        public readonly ?int $taskId = null,
        public readonly int $startedAt = 0,
        public readonly int $hiccupAttempt = 0,
    ) {
        $this->onQueue(self::QUEUE);
    }

    public function handle(ApplicationSynchronizer $synchronizer): void
    {
        $application = Application::query()->find($this->applicationId);
        $install = $application?->wordpressInstall;
        if ($this->finishing) {
            if ($application !== null && $install?->status === WordPressInstall::FINISHED) {
                $this->afterFinish($application, $install, $synchronizer);
            }

            return;
        }
        if ($application === null || $install === null || $install->status !== WordPressInstall::IN_PROGRESS) {
            return;
        }
        $from = Payload::nullableString($install->params['template'] ?? null);
        if ($from === null || $from === '') {
            return;
        }

        $startedAt = $this->startedAt > 0 ? $this->startedAt : now()->getTimestamp();
        if (now()->getTimestamp() >= $startedAt + self::WALL_CLOCK_SECONDS) {
            $this->fail($application, $install, self::TIMED_OUT);

            return;
        }

        if ($this->taskId === null) {
            $this->attach($application, $install, $from, $startedAt);
        } else {
            $this->poll($application, $install, $this->taskId, $startedAt, $synchronizer);
        }
    }

    /**
     * Safety net: any unexpected exception still ends the CA spinner.
     */
    public function failed(?Throwable $exception = null): void
    {
        $application = Application::query()->find($this->applicationId);
        $install = $application?->wordpressInstall;
        if ($application !== null && $install?->status === WordPressInstall::FINISHED && ! $this->finishing) {
            // The site is made; the notifications and the sync still have to run.
            Log::warning('WordPress template installation: the steps after the install are queued again', [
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

        $this->fail($application, $install, InstallWordPressJob::GENERIC_FAILURE);
    }

    private function attach(Application $application, WordPressInstall $install, string $from, int $startedAt): void
    {
        $stored = self::storedSource($install);
        try {
            $projects = new ProjectsApi($application->engine());
            $task = Payload::object(($stored !== null
                ? $projects->attachTemplate($application->engineProject(), $stored)
                : $projects->attachCopy($application->engineProject(), $from))->json('data'));
        } catch (EngineUnavailableException) {
            $this->again(null, $startedAt, $this->hiccupAttempt + 1);

            return;
        } catch (EngineRequestException $e) {
            // A store the Engine cannot read is refused with a 502 of its own:
            // not a hiccup of the Engine, so it is not asked again for an hour.
            if (! TemplateInstallFailure::storeUnreachable($e) && ($e->engineStatus >= 500 || ProjectsApi::isBusy($e))) {
                $this->again(null, $startedAt, ProjectsApi::isBusy($e) ? 0 : $this->hiccupAttempt + 1, self::BUSY_SECONDS);

                return;
            }
            $this->fail($application, $install, $stored !== null ? TemplateInstallFailure::refusal($e) : TemplateInstallFailure::copyRefusal($e));

            return;
        } catch (EngineValidationException|ProjectProtectedException $e) {
            $this->fail($application, $install, $stored !== null ? TemplateInstallFailure::refusal($e) : TemplateInstallFailure::copyRefusal($e));

            return;
        } catch (EngineException $e) {
            report($e);
            $this->fail($application, $install, EngineErrors::message($e));

            return;
        }

        $taskId = Payload::int($task['id'] ?? null);
        if ($taskId === null) {
            $this->fail($application, $install, InstallWordPressJob::GENERIC_FAILURE);

            return;
        }

        $this->again($taskId, $startedAt, 0);
    }

    private function poll(Application $application, WordPressInstall $install, int $taskId, int $startedAt, ApplicationSynchronizer $synchronizer): void
    {
        try {
            $task = $application->engine()->task($taskId);
        } catch (EngineUnavailableException) {
            $this->again($taskId, $startedAt, $this->hiccupAttempt + 1);

            return;
        } catch (EngineRequestException $e) {
            if ($e->engineStatus >= 500) {
                $this->again($taskId, $startedAt, $this->hiccupAttempt + 1);

                return;
            }
            $this->fail($application, $install, EngineErrors::message($e));

            return;
        } catch (EngineException|EngineValidationException $e) {
            $this->fail($application, $install, EngineErrors::message($e));

            return;
        }

        $status = Payload::nullableString($task['status'] ?? null);
        if ($status === 'queued' || $status === 'running') {
            $this->again($taskId, $startedAt, 0);

            return;
        }
        if ($status === 'completed') {
            if (! $this->claimAdministrator($application, $install)) {
                $this->again($taskId, $startedAt, $this->hiccupAttempt + 1);

                return;
            }
            $this->recordAdministrator($install, Payload::object($task['details'] ?? null));
            self::setTitle($application, $install);
            $this->finish($application, $install, $synchronizer);

            return;
        }

        // failed or cancelled: the Engine put the project back to empty (a new
        // project made from a template stays, failed). Its error can name the
        // account's home paths, which the CA must not see.
        $message = TaskOutcome::error($task);
        $message = self::storedSource($install) !== null
            ? TemplateInstallFailure::task($message, TaskOutcome::errorCode($task), TaskOutcome::keyFingerprint($task))
            : ($message !== null && $message !== '' ? EngineText::sanitize($message) : null);
        if (($install->params['new_project'] ?? false) === true) {
            $this->failNewProject($application, $install, $message ?? InstallWordPressJob::GENERIC_FAILURE, $synchronizer);

            return;
        }
        $this->fail($application, $install, $message ?? InstallWordPressJob::GENERIC_FAILURE);
    }

    /**
     * The `source` of an install from the template store, as recorded when it
     * started; null for a copy of a frozen copy.
     *
     * @return array{type: string, container: int|string, name: string, wordpress?: array<string, string>}|null
     */
    private static function storedSource(WordPressInstall $install): ?array
    {
        $stored = Payload::object($install->params['template_store'] ?? null);
        $container = $stored['container'] ?? null;
        $name = Payload::nullableString($stored['name'] ?? null);
        if ((! is_int($container) && ! is_string($container)) || $name === null || $name === '') {
            return null;
        }

        $source = ['type' => 'template', 'container' => $container, 'name' => $name];
        $password = Payload::nullableString($install->params['admin_password'] ?? null);
        if ($password !== null && $password !== '') {
            $source['wordpress'] = [
                'admin_user' => Payload::string($install->params['admin_user'] ?? ''),
                'admin_email' => Payload::string($install->params['admin_email'] ?? ''),
                'admin_password' => $password,
            ];
        }

        return $source;
    }

    /**
     * A WordPress copied from a frozen copy gets the install form's
     * administrator from the panel ({@see TemplateAdministrator}); a template
     * from the store got it from the Engine, and a non-WordPress copy has none.
     * The login, or why it could not be set, is kept on the install.
     *
     * False while the Engine cannot be reached, a few times; the rule finds the
     * user it touched before, so a second run changes nothing else.
     */
    private function claimAdministrator(Application $application, WordPressInstall $install): bool
    {
        $params = $install->params;
        $password = Payload::nullableString($params['admin_password'] ?? null);
        $type = Payload::nullableString($params['type'] ?? null) ?? Application::TYPE_WORDPRESS;
        if (self::storedSource($install) !== null || $type !== Application::TYPE_WORDPRESS || $password === null || $password === '') {
            return true;
        }

        try {
            $params['admin_login'] = app(TemplateAdministrator::class)->claim(
                $application,
                Payload::string($params['admin_user'] ?? ''),
                Payload::string($params['admin_email'] ?? ''),
                $password,
            );
            unset($params['admin_error']);
        } catch (EngineException|EngineValidationException|ProjectProtectedException $e) {
            $hiccup = $e instanceof EngineUnavailableException || ($e instanceof EngineRequestException && $e->engineStatus >= 500);
            if ($hiccup && $this->hiccupAttempt < self::ADMINISTRATOR_ATTEMPTS) {
                return false;
            }
            $params['admin_error'] = EngineText::sanitize(EngineErrors::message($e));
        }
        $install->params = $params;

        return true;
    }

    /**
     * The form's title on a new WordPress site; the site is made either way.
     * A new project made from a template has no form title: its record names
     * the domain.
     */
    private static function setTitle(Application $application, WordPressInstall $install): void
    {
        $title = Payload::string($install->params['title'] ?? null);
        $type = Payload::nullableString($install->params['type'] ?? null) ?? Application::TYPE_WORDPRESS;
        if ($title === '' || $type !== Application::TYPE_WORDPRESS || ($install->params['new_project'] ?? false) === true) {
            return;
        }

        try {
            (new WordPressApi($application->engine(), $application->wordpressInstallPath()))
                ->setOption($application->engineProject(), 'blogname', ['value' => $title]);
        } catch (EngineException|EngineValidationException|ProjectProtectedException $e) {
            Log::warning('WordPress template installation: the site title was not set', ['application_id' => $application->id, 'message' => $e->getMessage()]);
        }
    }

    /**
     * The WordPress login the Engine gave the customer
     * (`wordpress.admin_login` of the finished task), or why it could not set
     * the administrator (`wordpress.admin_error`; the site is made either way).
     * The password is not kept once the site is made.
     *
     * @param  array<string, mixed>  $details  the finished task's `details`
     */
    private function recordAdministrator(WordPressInstall $install, array $details): void
    {
        $params = $install->params;
        unset($params['admin_password']);
        if (self::storedSource($install) !== null) {
            $wordpress = Payload::object($details['wordpress'] ?? null);
            $login = Payload::nullableString($wordpress['admin_login'] ?? null);
            $error = Payload::nullableString($wordpress['admin_error'] ?? null);
            if ($login !== null && $login !== '') {
                $params['admin_login'] = $login;
            }
            if ($error !== null && $error !== '') {
                $params['admin_error'] = EngineText::sanitize($error);
            }
        }
        $install->params = $params;
    }

    /**
     * A new project the Engine could not restore from the template: it stays
     * on the Engine with its error, deletable, and its row shows it (as a
     * project a backup could not be restored into). There is nothing to
     * install again, so the install record goes.
     */
    private function failNewProject(Application $application, WordPressInstall $install, string $message, ApplicationSynchronizer $synchronizer): void
    {
        $install->delete();
        try {
            $synchronizer->sync($application->engine_id);
        } catch (EngineException $e) {
            report($e);
        }
        ClientAreaNotificationRequested::dispatch($application->refresh(), InstallWordPressJob::FAILED_TYPE, message: $message, isError: true, includeInstance: true);
    }

    private function finish(Application $application, WordPressInstall $install, ApplicationSynchronizer $synchronizer): void
    {
        // The version is read while the install still runs, so the project
        // never reads `active` with no WordPress version ({@see afterFinish()}).
        $type = Payload::nullableString($install->params['type'] ?? null) ?? Application::TYPE_WORDPRESS;
        if ($type === Application::TYPE_WORDPRESS) {
            $application->forceFill(['type' => $type])->save();
            app(ProjectWordPressDetails::class)->refresh($application);
        }
        $install->fill(['status' => WordPressInstall::FINISHED, 'error' => null])->save();
        $this->afterFinish($application, $install, $synchronizer, factsRead: true);
    }

    /**
     * Everything after the install itself; each step may run again, so a job
     * a worker stop cut off here is queued once more ({@see failed()}).
     */
    private function afterFinish(Application $application, WordPressInstall $install, ApplicationSynchronizer $synchronizer, bool $factsRead = false): void
    {
        $type = Payload::nullableString($install->params['type'] ?? null) ?? Application::TYPE_WORDPRESS;
        $application->forceFill(['type' => $type])->save();
        if ($type === Application::TYPE_WORDPRESS && ! $factsRead) {
            // The Installation card reads the version from this cache: read
            // before the project leaves `pending`, so it never reads `active`
            // without one.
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
        if ($type === Application::TYPE_WORDPRESS) {
            $siteCreated = new WordPressSiteCreated($application, WordPressSiteCreated::TEMPLATE, InstallWordPressJob::FINISHED_TYPE);
            event($siteCreated);
            if ($siteCreated->finishedNotificationHeld()) {
                return;
            }
        }
        ClientAreaNotificationRequested::dispatch($application, InstallWordPressJob::FINISHED_TYPE, includeInstance: true);
    }

    private function fail(Application $application, WordPressInstall $install, string $message): void
    {
        $install->update(['status' => WordPressInstall::FAILED, 'error' => $message]);
        InstallWordPressJob::syncAfterFailure($application);
        ClientAreaNotificationRequested::dispatch($application->refresh(), InstallWordPressJob::FAILED_TYPE, message: $message, isError: true, includeInstance: true);
    }

    private function again(?int $taskId, int $startedAt, int $hiccupAttempt, int $wait = self::POLL_SECONDS): void
    {
        $delay = EnginePoll::delay($hiccupAttempt, $wait);

        self::dispatch($this->applicationId, $taskId, $startedAt, $hiccupAttempt)->delay(now()->addSeconds($delay));
    }
}
