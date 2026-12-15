<?php

namespace PanelAlpha\ClientArea\Projects;

use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Contracts\ApplicationRepository;
use PanelAlpha\ClientArea\Contracts\CrossServerBackups;
use PanelAlpha\ClientArea\Events\ProjectDomainCreated;
use PanelAlpha\ClientArea\Hosting\PlanPhpVersions;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Provisioning\BackupSource;
use PanelAlpha\ClientArea\Provisioning\CrossServerRefusal;
use PanelAlpha\ClientArea\Provisioning\StoredBackupSource;
use PanelAlpha\ClientArea\Support\AddonDomain;
use PanelAlpha\ClientArea\Support\EngineErrors;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Api\AccountsApi;
use PanelAlpha\EngineClient\Api\BackupsApi;
use PanelAlpha\EngineClient\Api\DomainsApi;
use PanelAlpha\EngineClient\Api\StoredBackupsApi;
use PanelAlpha\EngineClient\Contracts\EngineResolver;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;
use PanelAlpha\EngineClient\Support\StoredBackup;

/**
 * A backup restored on another server than the one that took it (create from
 * backup into a service on another server, and a copy onto another server).
 *
 * The other Engine reads the backup by its manifest from the remote store the
 * writing Engine backed up into (Engine 2.5.0, `backup_source_stored`).
 * {@see self::onto()} refuses, before anything is created, a backup that
 * cannot be restored there: on a server's own disk, without a manifest, of the
 * files or databases alone, or with missing items.
 *
 * Such a restore brings the files, the databases and one domain; limits and
 * settings are the target service's plan's. What the Engine does not restore
 * is set again where safe ({@see self::settle()}) or named to the user.
 */
final class CrossServerRestore
{
    /** The field a refusal is reported on, as the create-from-backup form names the backup. */
    public const string FIELD = 'backup_id';

    public function __construct(
        private readonly CrossServerBackups $cross,
        private readonly EngineResolver $engines,
        private readonly PlanPhpVersions $phpVersions,
        private readonly ApplicationRepository $applications,
    ) {}

    /**
     * The same backup as the Engine `$targetEngineId` reads it from the
     * store, ready to make a project from there.
     *
     * @param  string  $field  the request field a refusal names
     *
     * @throws ValidationException the store is not shared, the target cannot read it, or the backup cannot be restored from it
     */
    public function onto(BackupSource $source, int $targetEngineId, string $field = self::FIELD): BackupSource
    {
        $target = $this->engines->forEngine($targetEngineId);
        $stored = new StoredBackupsApi($target);
        if (! $stored->available()) {
            throw self::refuse($field, StoredBackupFailure::crossServer(new CrossServerRefusal(CrossServerRefusal::ENGINE_OUTDATED)));
        }

        $containerId = $this->containerOf($source, $field);
        if ($containerId === null) {
            throw self::refuse($field, StoredBackupFailure::crossServer(new CrossServerRefusal(CrossServerRefusal::LOCAL_STORE)));
        }

        try {
            $reader = $this->cross->readerOn($targetEngineId, $source->engineId(), $containerId);
        } catch (CrossServerRefusal $e) {
            throw self::refuse($field, StoredBackupFailure::crossServer($e));
        }

        try {
            $backup = $stored->inspect($reader, $source->projectUsername(), $source->backupId);
        } catch (EngineRequestException|EngineValidationException $e) {
            throw self::refuse($field, StoredBackupFailure::refusal($e));
        } catch (EngineException $e) {
            throw self::refuse($field, EngineErrors::message($e));
        }
        if (! $backup->restorable) {
            throw self::refuse($field, StoredBackupFailure::message($backup->refusalCode, $backup->refusalMessage));
        }

        return $source->readOn(new StoredBackupSource($targetEngineId, $reader, $backup));
    }

    /**
     * After the restore: set again what the manifest records but the Engine
     * does not restore, and answer what was left out. A failure here is
     * reported, never thrown, since the site itself is in place.
     *
     * Always: the main domain's PHP version, when the server and plan allow it.
     *
     * Only when the source project is gone (`$moved`): its cron jobs (the old
     * home path pointed at the new one) and its additional domains no project
     * uses. While the source exists the jobs would run twice and the domains
     * still serve the source.
     *
     * Never: certificates (the new server issues its own), FTP/SFTP logins and
     * the site password (only hashes are kept), php.ini directives (no project
     * route) and proxy rules (old addresses). They are named in the note.
     *
     * @param  array{container: int, project: string, backup: int, moved?: bool}  $reference  {@see StoredBackupSource::reference()}
     * @return array{not_restored: list<string>, restored: array{php_version: string|null, cron_jobs: int, extra_domains: list<string>}, note: string}
     */
    public function settle(Application $application, array $reference): array
    {
        $restored = ['php_version' => null, 'cron_jobs' => 0, 'extra_domains' => []];
        try {
            $backup = (new StoredBackupsApi($application->engine()))->inspect($reference['container'], $reference['project'], $reference['backup']);
        } catch (EngineException|EngineValidationException $e) {
            report($e);

            return ['not_restored' => StoredBackup::NOT_RESTORED, 'restored' => $restored, 'note' => StoredBackupFailure::note([])];
        }

        $notRestored = $backup->notRestored();
        $restored['php_version'] = $this->restorePhpVersion($application, (string) $application->domain, $backup->mainPhpVersion());
        if (($reference['moved'] ?? false) === true) {
            $jobs = $backup->cronJobs();
            $restored['cron_jobs'] = $this->restoreCronJobs($application, $backup);
            if ($jobs !== [] && $restored['cron_jobs'] === count($jobs)) {
                $notRestored = array_values(array_diff($notRestored, ['cron_jobs']));
            }
            $extra = $backup->extraDomains();
            $restored['extra_domains'] = $this->restoreDomains($application, $backup);
            if ($extra !== [] && count($restored['extra_domains']) === count($extra)) {
                $notRestored = array_values(array_diff($notRestored, ['extra_domains']));
            }
        }
        // The PHP version was the only PHP setting the manifest had beside the plan's.
        if ($restored['php_version'] !== null && ! $backup->hasAccountPhpDirectives()) {
            $notRestored = array_values(array_diff($notRestored, ['php']));
        }

        return ['not_restored' => $notRestored, 'restored' => $restored, 'note' => StoredBackupFailure::note($notRestored, $restored)];
    }

    /**
     * The Engine container that keeps the backup on the Engine that wrote it
     * (`container_id` of the Engine's backup); null when the Engine names none.
     *
     * @throws ValidationException the backup's Engine does not answer
     */
    private function containerOf(BackupSource $source, string $field): ?int
    {
        if ($source->keptBackup !== null || $source->project === null) {
            return Payload::int(($source->keptBackup->engine_data ?? [])['container_id'] ?? null);
        }

        try {
            $backup = (new BackupsApi($source->project->engine()))->show($source->project->engineProject(), $source->backupId);
        } catch (EngineException|EngineValidationException $e) {
            throw self::refuse($field, EngineErrors::message($e));
        }

        return Payload::int($backup['container_id'] ?? null);
    }

    /** The PHP version set on one of the new project's domains; null when none was (a container, no version, or one the server or the plan does not offer). */
    private function restorePhpVersion(Application $application, string $domain, ?string $version): ?string
    {
        if ($version === null || $domain === '' || $application->isContainer()) {
            return null;
        }

        try {
            $domains = new DomainsApi($application->engine());
            // A plan that names the versions its projects may run decides; one
            // that only keeps its users from changing the version does not: the
            // site gets back the version it ran.
            $allowed = $this->phpVersions->allowed($application);
            if (! in_array($version, $domains->availablePhpVersions(), true) || ($allowed !== null && $allowed !== [] && ! in_array($version, $allowed, true))) {
                return null;
            }
            if ($domains->phpVersion($application->engineProject(), $domain) !== $version) {
                $domains->setPhpVersion($application->engineProject(), $domain, ['version' => $version]);
            }
        } catch (EngineException|EngineValidationException $e) {
            report($e);

            return null;
        }

        return $version;
    }

    /**
     * The cron jobs of a project that is gone, made again; a command that
     * names the old account's home names the new one. Returns how many were
     * made; a job the Engine refuses is reported and left out.
     */
    private function restoreCronJobs(Application $application, StoredBackup $backup): int
    {
        $accounts = new AccountsApi($application->engine());
        $oldHome = '/home/'.$backup->project.'/';
        $newHome = '/home/'.$application->engine_username.'/';
        $made = 0;
        foreach ($backup->cronJobs() as $job) {
            $job['command'] = str_replace($oldHome, $newHome, $job['command']);
            if ($job['service'] === null) {
                unset($job['service']);
            }
            try {
                $accounts->createCronJob($application->engineProject(), $job);
                $made++;
            } catch (EngineException|EngineValidationException $e) {
                report($e);
            }
        }

        return $made;
    }

    /**
     * The additional domains of a project that is gone, added again: only a
     * name no project of the panel has, a subdomain only below a domain the
     * new project has, each with the PHP version it ran. A domain the Engine
     * refuses is reported and left out.
     *
     * @return list<string> the domains added
     */
    private function restoreDomains(Application $application, StoredBackup $backup): array
    {
        $extra = $backup->extraDomains();
        if ($extra === []) {
            return [];
        }

        $inUse = array_map(strtolower(...), $this->applications->domainsInUse());
        $own = [strtolower((string) $application->domain)];
        $api = new DomainsApi($application->engine());
        $added = [];
        foreach ($extra as $domain) {
            $name = strtolower($domain['domain']);
            $parent = $domain['parent_domain'] === null ? null : strtolower($domain['parent_domain']);
            if (in_array($name, $inUse, true) || ($domain['type'] === 'sub' && ! in_array($parent, $own, true))) {
                continue;
            }

            $params = ['domain' => $name, 'type' => $domain['type']];
            if ($domain['type'] === 'sub') {
                $params['parent_domain'] = $parent;
            }
            $aliases = array_values(array_filter($domain['aliases'], static fn (string $alias): bool => ! in_array(strtolower($alias), $inUse, true)));
            if ($aliases !== []) {
                $params['aliases'] = $aliases;
            }
            try {
                $api->createDomain($application->engineProject(), AddonDomain::withWwwAlias($params));
            } catch (EngineException|EngineValidationException $e) {
                report($e);

                continue;
            }
            $own[] = $name;
            $added[] = $name;
            try {
                ProjectDomainCreated::dispatch($application, $name, $domain['type']);
            } catch (\Throwable $e) {
                report($e);
            }
            $this->restorePhpVersion($application, $name, $domain['php_version']);
        }

        return $added;
    }

    private static function refuse(string $field, string $message): ValidationException
    {
        return ValidationException::withMessages([$field => [$message]]);
    }
}
