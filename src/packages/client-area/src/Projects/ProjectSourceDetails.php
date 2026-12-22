<?php

namespace PanelAlpha\ClientArea\Projects;

use DateTimeInterface;
use Illuminate\Support\Facades\Cache;
use PanelAlpha\ClientArea\Jobs\Application\RefreshProjectSourceJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;

/**
 * What the Source card of a deployed (git/files) project shows on its General
 * page: the stack label, the database container and the last deploy. The CA
 * reads `details.detected_stack.label`, `source.database {present, label}` and
 * `source.last_deploy {status, finished_at}` (`FilesSourceInfoCard.vue:101-134`,
 * `GitSourceInfoCard.vue`).
 *
 * Only the single project answer carries it, and it never calls the Engine:
 * facts come from the cache, and missing or stale ones (FRESH_SECONDS) queue
 * {@see RefreshProjectSourceJob}. Stale facts are shown meanwhile, except a
 * cached `running` deploy, shown only until RUNNING_TRUST_SECONDS so an ended
 * deploy cannot keep the card waiting.
 */
final class ProjectSourceDetails
{
    /** Facts older than this are still shown, and the view queues a refresh. */
    public const FRESH_SECONDS = 300;

    /** How long refreshed facts are kept at all. */
    public const KEEP_SECONDS = 86400;

    /**
     * How long a `running` last deploy is shown when the facts are not
     * refreshed: a deploy that ended while the refresh could not run must not
     * keep the Upload new version dialog waiting for the facts' whole life.
     */
    public const RUNNING_TRUST_SECONDS = 1800;

    /** @var list<string> */
    private const DATABASE_SERVICE_NAMES = ['db', 'database', 'postgres', 'postgresql', 'mysql', 'mariadb'];

    /** @var list<string> */
    private const DATABASE_ENGINES = ['mariadb', 'mysql', 'postgres', 'postgresql'];

    public function __construct(
        private readonly StackDetector $stacks,
        private readonly DeployHistoryService $history,
    ) {}

    /**
     * The presented project with its Source card facts filled in; a project
     * without a `source` (WordPress, a classic site) is returned unchanged.
     *
     * @param  array<string, mixed>  $project
     * @return array<string, mixed>
     */
    public function apply(Application $application, array $project): array
    {
        $source = $project['source'] ?? null;
        if (! is_array($source)) {
            return $project;
        }

        /** @var mixed $cached */
        $cached = Cache::get(self::cacheKey($application));
        $facts = is_array($cached) ? Payload::object($cached['facts'] ?? null) : [];
        $refreshedAt = is_array($cached) ? Payload::int($cached['refreshed_at'] ?? null) : null;
        if ($refreshedAt === null || $refreshedAt < now()->getTimestamp() - self::FRESH_SECONDS) {
            RefreshProjectSourceJob::dispatch($application->id)->onConnection('database');
        }
        if ($facts === []) {
            return $project;
        }

        $details = Payload::object($project['details'] ?? []);
        $details['detected_stack'] = [
            'label' => Payload::nullableString($facts['label'] ?? null),
            'name' => Payload::nullableString($facts['name'] ?? null),
            'version' => Payload::nullableString($facts['version'] ?? null),
            'services' => Payload::objects($facts['services'] ?? []),
            'runtime' => Payload::nullableString($facts['runtime'] ?? null),
        ];
        $project['details'] = $details;

        $database = Payload::object($facts['database'] ?? []);
        $source['database'] = $database === [] ? ['present' => false, 'label' => null] : $database;
        $lastDeploy = Payload::object($facts['last_deploy'] ?? []);
        if (! $this->runningTrusted($lastDeploy, $refreshedAt)) {
            $lastDeploy = [];
        }
        $source['last_deploy'] = $lastDeploy === [] ? null : $lastDeploy;
        $project['source'] = $source;

        return $project;
    }

    /**
     * Whether a cached `running` deploy is still shown: only while the facts
     * were refreshed recently. A files project waiting for its archive is the
     * one running deploy that stays (the CA uploads instead of waiting for it).
     *
     * @param  array<string, mixed>  $lastDeploy
     */
    private function runningTrusted(array $lastDeploy, ?int $refreshedAt): bool
    {
        if (Payload::nullableString($lastDeploy['status'] ?? null) !== DeployState::STATUS_RUNNING
            || ($lastDeploy['waiting_for_files'] ?? false) === true) {
            return true;
        }

        return $refreshedAt !== null && $refreshedAt >= now()->getTimestamp() - self::RUNNING_TRUST_SECONDS;
    }

    /**
     * Forget the cached facts: the next project answer queues a fresh read.
     */
    public static function forget(Application $application): void
    {
        Cache::forget(self::cacheKey($application));
    }

    /**
     * Read the facts from the Engine and keep them (the queued refresh, and
     * the manual "Refresh now"). Returns the stack that was read.
     *
     * With `$keepOnFailedRead` a container project whose containers could not
     * be read (the detector fell back to the repository label) leaves the
     * cache as it is and reads no deploy history, so one Engine hiccup does
     * not replace good facts with fallback facts.
     *
     * @return array<string, mixed>
     */
    public function refresh(Application $application, bool $keepOnFailedRead = false): array
    {
        $stack = $this->stacks->detect($application);

        if ($keepOnFailedRead && $application->isContainer() && ($stack['source'] ?? null) === 'repo_infer') {
            return $stack;
        }

        Cache::put(
            self::cacheKey($application),
            ['facts' => $this->facts($application, $stack), 'refreshed_at' => now()->getTimestamp()],
            self::KEEP_SECONDS,
        );

        return $stack;
    }

    /**
     * Whether the facts of this project are cached at all (fresh or stale).
     */
    public function hasEntry(Application $application): bool
    {
        return is_array(Cache::get(self::cacheKey($application)));
    }

    public static function cacheKey(Application $application): string
    {
        return 'client-area:project-source:'.$application->id;
    }

    /**
     * @param  array<string, mixed>  $stack  the detector's answer, which already names the stack
     * @return array{label: string, name: string, version: string|null, runtime: string|null, services: list<array<string, mixed>>, database: array{present: bool, label: string|null}, last_deploy: array{status: string, finished_at: string|null, waiting_for_files: bool}|null}
     */
    private function facts(Application $application, array $stack): array
    {
        $services = Payload::objects($stack['services'] ?? []);

        return [
            'label' => Payload::string($stack['label'] ?? ''),
            'name' => Payload::string($stack['name'] ?? ''),
            'version' => Payload::nullableString($stack['version'] ?? null),
            'runtime' => Payload::nullableString($stack['runtime'] ?? null),
            'services' => $services,
            'database' => $this->database($services),
            'last_deploy' => $this->lastDeploy($application),
        ];
    }

    /**
     * The newest deploy, in the CA's status
     * vocabulary (`finished`, `failed`, `running`, `cancelled`). A files project
     * whose files have not arrived yet is `running` and `waiting_for_files`: the
     * Upload new version dialog uploads instead of waiting for its end. A
     * project that waits for its repository has no deploy to show.
     *
     * @return array{status: string, finished_at: string|null, waiting_for_files: bool}|null
     */
    private function lastDeploy(Application $application): ?array
    {
        if ($application->waitsForRepository()) {
            return null;
        }

        try {
            $newest = $this->history->history($application)[0] ?? null;
        } catch (EngineException|EngineValidationException $e) {
            report($e);

            return null;
        }

        if ($newest === null) {
            return null;
        }

        return [
            'status' => $newest->status,
            'finished_at' => $newest->finishedAt?->format(DateTimeInterface::ATOM),
            // The Engine's waiting create deploy, or the create of a project the
            // panel has not deployed yet (an Engine task, not a task-less one).
            'waiting_for_files' => $newest->waitingForFiles || $application->onboarding_files_at !== null,
        ];
    }

    /**
     * The first database container: by service name
     * or image, labelled with the engine's name and the image tag.
     *
     * @param  list<array<string, mixed>>  $services
     * @return array{present: bool, label: string|null}
     */
    private function database(array $services): array
    {
        foreach ($services as $service) {
            $name = strtolower(trim(Payload::string($service['name'] ?? '')));
            $image = Payload::nullableString($service['image'] ?? null);
            $basename = StackDetector::imageBasename($image);
            $engine = strtolower($basename ?? $name);
            if (! in_array($name, self::DATABASE_SERVICE_NAMES, true) && ! in_array($engine, self::DATABASE_ENGINES, true)) {
                continue;
            }

            $display = match ($engine) {
                'mariadb' => 'MariaDB',
                'mysql' => 'MySQL',
                'postgres', 'postgresql' => 'PostgreSQL',
                default => ucfirst($basename ?? $name),
            };
            $tag = StackDetector::imageTag($image);

            return ['present' => true, 'label' => $tag !== null && $tag !== '' ? $display.' '.$tag : $display];
        }

        return ['present' => false, 'label' => null];
    }
}
