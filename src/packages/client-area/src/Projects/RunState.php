<?php

namespace PanelAlpha\ClientArea\Projects;

use PanelAlpha\ClientArea\Contracts\ServiceStatusGate;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressImport;
use PanelAlpha\ClientArea\Models\WordPressInstall;
use PanelAlpha\ClientArea\Support\EngineText;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * Whether a project runs as deployed, in the words the panel shows.
 *
 * A project's `status` is its suspension state (`active`, `suspended`, …) and
 * keeps its values. The Engine reports an application that runs but did not
 * come up cleanly as a partial deploy with `details.deployment_warnings`
 * while `app.status` stays `live`; the label ({@see displayStatus()}) is then
 * "running with errors", with the warnings beside it ({@see warnings()}).
 *
 * A certificate browsers refuse (`certificate_refused`) is not such a fault:
 * the app works and the `ssl` block already says it, so those warnings are
 * left out.
 *
 * A project whose app does not run at all (its first install failed, its
 * container is `down`, or the panel's WordPress install or import failed)
 * reads "running with errors" too. A failed redeploy after a success leaves
 * the earlier version serving, so it does not count.
 *
 * A `failed` project (a staging whose copy failed, a project whose hosting
 * account a control panel refused) keeps its label, and its warnings say why
 * it failed.
 */
final class RunState
{
    public const string RUNNING_WITH_ERRORS = 'running_with_errors';

    /** The Engine's finding code of a certificate browsers refuse (`PublicUrl::CERTIFICATE_REFUSED`). */
    public const string CERTIFICATE_REFUSED = 'certificate_refused';

    /** The same warning as a sentence, from an Engine that stored no codes or a list that sends sentences only. */
    private const string CERTIFICATE_SENTENCE = '/\bis served a certificate browsers will refuse\b/i';

    /**
     * The warning of a files project whose archive never arrived: the Engine serves its placeholder page, so the
     * project must not read as a working site.
     */
    public const string WAITING_FOR_FILES = 'The project is waiting for its files: nothing was deployed yet. Upload a .zip or .tar.gz archive to finish the deployment.';

    /** The warning of a project created for a Git source that has no repository yet, which serves the same page. */
    public const string WAITING_FOR_REPOSITORY = 'The project is waiting for its repository: nothing was deployed yet. Connect a Git repository to finish the deployment.';

    /** The warning of a project whose install failed when the Engine recorded no error text. */
    public const string INSTALL_FAILED = 'The installation failed.';

    /** A line of git's progress output in a deploy error ("Cloning into '…'...", "remote: …"). */
    private const string GIT_PROGRESS = '/^(Cloning into |remote: |Receiving objects|Resolving deltas|Counting objects|Compressing objects|Enumerating objects|Updating files)/';

    /** The warning of a project whose import failed when no error text was kept. */
    public const string IMPORT_FAILED = 'The WordPress import failed.';

    /** The warning of a staging whose copy failed when no error text was kept. */
    public const string STAGING_FAILED = 'The staging copy failed.';

    /** The status, and label, of a project whose create, install or staging copy failed. */
    public const string FAILED = 'failed';

    /** The warning of a project whose container the Engine did not find running. */
    public const string NOT_RUNNING = 'The app is not running.';

    /**
     * The status label of the project: its `status`, or
     * {@see self::RUNNING_WITH_ERRORS} for an active project whose last deploy
     * finished with warnings or whose app does not run. A suspended or pending
     * project keeps its own.
     */
    public static function displayStatus(Application $application): string
    {
        $status = (string) $application->status;
        if ($status !== 'active' || (self::down($application) === null && ! self::partial($application))) {
            return $status;
        }

        // A service that is not active has its sites answer 503 through the
        // webserver: that is the suspension, which its banner already says,
        // not a fault of the app.
        return app(ServiceStatusGate::class)->projectRefusal($application) === null ? self::RUNNING_WITH_ERRORS : $status;
    }

    /**
     * The Engine's warnings of a project that runs with errors, one sentence
     * each, with server paths and task ids replaced; for a `failed` project
     * the reason it failed ({@see failureReasons()}); empty otherwise. A
     * warning is a finding (`{code, message}`) or, from an older Engine, a
     * sentence. A control panel's own words (its error ids, the server's
     * login) read as the client can act on them ({@see EngineText::forClient()}),
     * except for the Admin API, which keeps them.
     *
     * @return list<string>
     */
    public static function warnings(Application $application): array
    {
        $display = self::displayStatus($application);
        if ($display === self::FAILED) {
            return EngineText::allForClient(self::failureReasons($application));
        }
        if ($display !== self::RUNNING_WITH_ERRORS) {
            return [];
        }

        $down = self::down($application);

        return EngineText::allForClient([...($down === null ? [] : [$down]), ...self::faults($application)]);
    }

    /**
     * Why a `failed` project failed, one sentence, or none when that is not
     * known: a staging's failed copy (the reason the watcher kept, as the
     * Engine drops the failed destination), otherwise its failed create or
     * install (a control panel's refusal of the hosting account, the panel's
     * failed WordPress install or import).
     *
     * @return list<string>
     */
    private static function failureReasons(Application $application): array
    {
        if ($application->isStaging()) {
            return [self::stagingFailure($application->staging_create_error)];
        }

        $down = self::down($application);

        return $down === null || $down === self::NOT_RUNNING ? [] : [$down];
    }

    /**
     * The failed staging copy's first line, in the panel's words, or
     * {@see self::STAGING_FAILED} without one.
     */
    private static function stagingFailure(?string $error): string
    {
        $line = self::firstLine($error);
        if ($line === '') {
            return self::STAGING_FAILED;
        }

        return 'The staging copy failed: '.(EngineText::friendly($line) ?? EngineText::sanitize($line));
    }

    /**
     * Why the app of the project does not run, as one sentence, or null while
     * it runs or that is not known.
     */
    private static function down(Application $application): ?string
    {
        $details = self::details($application);
        $app = Payload::nullableString(Payload::object(($application->engine_payload ?? [])['app'] ?? null)['status'] ?? null);
        if ($app === 'building') {
            return null;
        }
        if ($application->onboarding_files_at !== null) {
            return self::WAITING_FOR_FILES;
        }
        if ($application->waitsForRepository()) {
            return self::WAITING_FOR_REPOSITORY;
        }

        // "Install WordPress" on a classic project is the panel's own job
        // (`WordPressInstall`): the Engine's deploy succeeded and its
        // placeholder page is served, but WordPress is not there, as
        // `async_status.installation = failed` says.
        $install = $application->wordpressInstall;

        // A first deploy cut short records no error in the project; the
        // panel's failed install, when there is one, names the cause instead.
        $error = $details['error'] ?? null;
        if (self::firstDeployFailed($application)
            && ((is_string($error) && trim($error) !== '') || ! $install instanceof WordPressInstall || $install->status !== WordPressInstall::FAILED)) {
            return self::failure($error);
        }

        if ($install instanceof WordPressInstall && $install->status === WordPressInstall::FAILED) {
            return self::failure($install->error);
        }

        // The import fills the project the panel made for it. A failed (or
        // dead) one leaves the Engine's fresh WordPress serving with none of
        // the source's content.
        $import = $application->wordpressImport;
        if ($import instanceof WordPressImport && ($import->status === WordPressImport::FAILED || $import->isStale())) {
            return self::importFailure($import->error);
        }

        return $app === 'down' ? self::NOT_RUNNING : null;
    }

    /**
     * Whether the project's first deploy failed: its last deploy failed and
     * none before it succeeded, so nothing of it serves.
     *
     * The Engine records that in the project (`details.deployment_status =
     * failed`, no `deployed_before`) only when its deploy job sees the failure.
     * A deploy whose process died (a reboot, an out-of-memory kill) is closed
     * in its deploy log alone (`DeployLogger::closeOrphanedStatus()`), and only
     * `app.status = failed` says it. A project whose earlier deploy succeeded
     * does not count: the version before still serves.
     */
    public static function firstDeployFailed(Application $application): bool
    {
        $details = self::details($application);
        if (($details['deployed_before'] ?? null) === true) {
            return false;
        }

        $outcome = Payload::nullableString($details['deployment_status'] ?? null);
        if ($outcome === 'failed') {
            return true;
        }
        $app = Payload::nullableString(Payload::object(($application->engine_payload ?? [])['app'] ?? null)['status'] ?? null);

        return $app === 'failed' && ! in_array($outcome, ['success', 'partial'], true);
    }

    /**
     * Whether the Engine says no deploy of the project ever succeeded, so a
     * deploy that starts now is its first. A project whose Engine reports no
     * `app.status` is not known to be empty.
     */
    public static function nothingDeployed(Application $application): bool
    {
        $details = self::details($application);
        if (($details['deployed_before'] ?? null) === true || in_array($details['deployment_status'] ?? null, ['success', 'partial'], true)) {
            return false;
        }
        $app = Payload::nullableString(Payload::object(($application->engine_payload ?? [])['app'] ?? null)['status'] ?? null);

        return in_array($app, ['none', 'building', 'failed'], true);
    }

    /**
     * The Engine's error of a failed install, its first line, made safe for
     * the customer; the plain sentence when it recorded none.
     */
    private static function failure(mixed $error): string
    {
        $line = '';
        // Without `u`, \R also splits inside a multibyte character (the 0x85 in "ą").
        foreach (is_string($error) ? (preg_split('/\R/u', trim(EngineText::utf8($error))) ?: []) : [] as $candidate) {
            $candidate = trim($candidate);
            // Git's progress output (e.g. "Cloning into ...") is not the reason,
            // and the root broker's transport error is the Engine's internals.
            if ($candidate === '' || preg_match(self::GIT_PROGRESS, $candidate) === 1) {
                continue;
            }
            $line = str_starts_with($candidate, 'pa-root:') ? '' : $candidate;
            break;
        }
        if ($line === '') {
            return self::INSTALL_FAILED;
        }

        return 'The installation failed: '.(EngineText::friendly($line) ?? EngineText::sanitize($line));
    }

    /**
     * The failed import's first line, in the panel's words, or
     * {@see self::IMPORT_FAILED} without one.
     */
    private static function importFailure(?string $error): string
    {
        $line = self::firstLine($error);
        if ($line === '') {
            return self::IMPORT_FAILED;
        }

        return 'The WordPress import failed: '.(EngineText::friendly($line) ?? EngineText::sanitize($line));
    }

    private static function firstLine(?string $text): string
    {
        return trim((string) ((preg_split('/\R/u', trim(EngineText::utf8((string) $text))) ?: [])[0] ?? ''));
    }

    /**
     * The deploy's warnings other than the public URL ones, sanitised.
     *
     * @return list<string>
     */
    private static function faults(Application $application): array
    {
        $stored = self::details($application)['deployment_warnings'] ?? null;
        $warnings = [];
        foreach (is_array($stored) ? $stored : [] as $warning) {
            $message = is_array($warning) ? ($warning['message'] ?? null) : $warning;
            if (! is_string($message) || trim($message) === '' || self::isPublicUrlWarning($warning, $message)) {
                continue;
            }
            $warnings[] = EngineText::sanitize(trim($message));
        }

        return array_values(array_unique($warnings));
    }

    /** The Engine's finding code of a name that resolves on this host or network only (`PublicUrl::UNRESOLVABLE`). */
    public const string PUBLIC_URL_UNRESOLVABLE = 'public_url_unresolvable';

    private const string UNRESOLVABLE_SENTENCE = '/\bis deployed but not reachable from the internet\b/i';

    /**
     * A refused certificate or a name only this network resolves: the app
     * answers, only visitors from the internet cannot open it.
     */
    private static function isPublicUrlWarning(mixed $warning, string $message): bool
    {
        $code = is_array($warning) ? ($warning['code'] ?? null) : null;

        return in_array($code, [self::CERTIFICATE_REFUSED, self::PUBLIC_URL_UNRESOLVABLE], true)
            || preg_match(self::CERTIFICATE_SENTENCE, $message) === 1
            || preg_match(self::UNRESOLVABLE_SENTENCE, $message) === 1;
    }

    /**
     * Whether the last deploy finished with warnings that are a fault of the
     * app: partial, and not only because of the certificate. A partial deploy
     * that recorded no readable warning at all still counts.
     *
     * A failed redeploy after a partial one leaves that version serving, and
     * the Engine keeps its warnings beside the failure
     * (`FailureRetention::failedDetails()` merges into the details): they
     * still describe the site, so they still count.
     */
    private static function partial(Application $application): bool
    {
        $details = self::details($application);
        $outcome = Payload::nullableString($details['deployment_status'] ?? null);
        $servingAfterFailure = $outcome === 'failed' && ($details['deployed_before'] ?? null) === true
            && self::faults($application) !== [];
        if ($outcome !== 'partial' && ! $servingAfterFailure) {
            return false;
        }

        $stored = $details['deployment_warnings'] ?? null;
        $publicUrlOnly = is_array($stored) && self::faults($application) === []
            && self::hasPublicUrlWarning($stored);

        return ! $publicUrlOnly;
    }

    /**
     * @param  array<mixed>  $stored
     */
    private static function hasPublicUrlWarning(array $stored): bool
    {
        foreach ($stored as $warning) {
            $message = is_array($warning) ? ($warning['message'] ?? null) : $warning;
            if (is_string($message) && self::isPublicUrlWarning($warning, $message)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    private static function details(Application $application): array
    {
        return Payload::object(($application->engine_payload ?? [])['details'] ?? null);
    }
}
