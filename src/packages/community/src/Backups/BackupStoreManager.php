<?php

namespace PanelAlpha\Community\Backups;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Support\EngineErrors;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Api\BackupsApi;
use PanelAlpha\EngineClient\Contracts\EngineResolver;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;
use PanelAlpha\EngineClient\Support\StoreTestFailure;

/**
 * Saves the one active backup store: tested on a temporary Engine container
 * first, then created (or, for a `local` store at the same place, reused).
 *
 * A changed store is always a new container: the Engine does not return remote
 * credentials, so two stores cannot be told apart, and updating one would
 * orphan its backups. A container this panel made is deleted once nothing uses
 * it (the Engine answers 409 until then); one it only reused never is. The
 * automatic backup schedules that use it move first to the store new backups
 * go to ({@see BackupScheduleMover}).
 *
 * One change to the store at a time ({@see self::LOCK}): two saves at once would each find no container at the
 * location and each create one, and the record of the containers this panel made is one setting.
 */
final class BackupStoreManager
{
    private const string NOT_CREATED = 'The Engine did not create the backup store.';

    public const string LOGIN_REFUSED = 'The server refused the login. Check the username and the password or private key.';

    public const string KEYS_REFUSED = 'The S3 store refused the access key. Check the access key and the secret key.';

    public const string UNREACHABLE = 'The server did not answer. Check the host and the port.';

    public const string BUSY = 'Another change to the backup store is running. Try again once it has finished.';

    public const string LOCK = 'community:backup-store:change';

    private const int LOCK_SECONDS = 300;

    public function __construct(
        private readonly EngineResolver $engines,
        private readonly BackupDefaults $defaults,
        private readonly BackupScheduleMover $schedules,
    ) {}

    /**
     * @param  array{driver: string, location: string, credentials?: array<string, string|int|bool|null>|null}  $store  validated BackupStoreRequest
     * @return array{container: array<string, mixed>, cleanup: array{id: int, container: string, reason: string|null}|null}  the Engine container resource and what became of the previous one
     *
     * @throws ValidationException
     */
    public function save(array $store): array
    {
        return $this->exclusively(fn (): array => $this->choose($store));
    }

    /**
     * @param  array{driver: string, location: string, credentials?: array<string, string|int|bool|null>|null}  $store
     * @return array{container: array<string, mixed>, cleanup: array{id: int, container: string, reason: string|null}|null}
     *
     * @throws ValidationException
     */
    private function choose(array $store): array
    {
        $api = $this->api();
        $fields = $this->fields($store);
        $previous = $this->defaults->storeId();
        $previousCreated = $previous !== null && $this->defaults->createdByPanel($previous);

        $this->test($api, $fields);

        $container = $fields['driver'] === 'local' ? $this->existingLocal($api, $fields['location']) : null;
        $created = $container === null;
        if ($container === null) {
            try {
                $container = $api->createContainer(['name' => 'panel-'.$fields['driver'].'-'.date('YmdHis').'-'.Str::lower(Str::random(4))] + $fields);
            } catch (EngineValidationException $e) {
                throw self::refused(EngineErrors::message($e));
            }
        }

        $id = Payload::int($container['id'] ?? null);
        if ($id === null) {
            throw self::refused(self::NOT_CREATED);
        }
        // A reused store this panel made earlier stays the panel's to delete.
        $this->defaults->rememberStore($id, $created);

        $cleanup = $previous !== null && $previous !== $id && $previousCreated ? $this->release($api, $previous) : null;

        return [
            'container' => $container,
            'cleanup' => $cleanup,
        ];
    }

    /**
     * Go back to the store the Engine uses when the panel chooses none: forget
     * the choice and delete the container this panel made when nothing uses it.
     *
     * @return array{id: int, container: string, reason: string|null}|null
     */
    public function remove(): ?array
    {
        return $this->exclusively(fn (): ?array => $this->unchoose());
    }

    /**
     * @return array{id: int, container: string, reason: string|null}|null
     */
    private function unchoose(): ?array
    {
        $id = $this->defaults->storeId();
        $created = $this->defaults->createdByPanel();
        $this->defaults->forgetStore();
        if ($id === null) {
            return null;
        }
        if (! $created) {
            return ['id' => $id, 'container' => 'kept', 'reason' => 'not_ours'];
        }

        return $this->release($this->api(), $id);
    }

    /**
     * Delete the containers this panel made that are no longer the chosen
     * store. One the Engine kept at a removal or a change (a schedule or a
     * backup still used it) goes once nothing uses it; one still in use stays
     * for the next run, as is every one while a change to the store runs. No Engine call when there is none.
     *
     * @return list<array{id: int, container: string, reason: string|null}>
     */
    public function discardUnused(): array
    {
        $lock = Cache::lock(self::LOCK, self::LOCK_SECONDS);
        if (! $lock->get()) {
            return [];
        }

        try {
            $this->defaults->reload();

            return $this->discardLeftovers();
        } finally {
            $lock->release();
        }
    }

    /**
     * @return list<array{id: int, container: string, reason: string|null}>
     */
    private function discardLeftovers(): array
    {
        $current = $this->defaults->storeId();
        $ids = array_values(array_filter($this->defaults->createdStoreIds(), static fn (int $id): bool => $id !== $current));
        if ($ids === []) {
            return [];
        }

        $api = $this->api();
        $results = [];
        foreach ($ids as $id) {
            $results[] = $this->release($api, $id);
        }

        return $results;
    }

    /**
     * Whether the owner chose a store (the Engine's own store is not a choice).
     */
    public function selected(): bool
    {
        return $this->defaults->storeId() !== null;
    }

    /**
     * Whether the chosen store's container is one this panel made.
     */
    public function createdHere(): bool
    {
        return $this->defaults->storeId() !== null && $this->defaults->createdByPanel();
    }

    /**
     * The active store: the saved one while the Engine lists it, else the
     * Engine's default, else the first.
     *
     * @return array{id: int, name: string, driver: string, location: string}|null
     */
    public function current(): ?array
    {
        $container = SettingsBackupDestination::pick($this->api()->containers(), $this->defaults->storeId());
        $id = Payload::int($container['id'] ?? null);
        if ($container === null || $id === null) {
            return null;
        }

        return [
            'id' => $id,
            'name' => Payload::string($container['name'] ?? ''),
            'driver' => Payload::string($container['driver'] ?? ''),
            'location' => Payload::string($container['location'] ?? ''),
        ];
    }

    /**
     * Write and remove a probe on a temporary container; the container never
     * outlives the call.
     *
     * @param  array{driver: 'local'|'s3'|'ftp'|'ftps'|'sftp', location: string, credentials?: array<string, string|int|bool>}  $fields
     *
     * @throws ValidationException
     */
    private function test(BackupsApi $api, array $fields): void
    {
        $probeId = null;
        try {
            $created = $api->createContainer(['name' => 'panel-store-test-'.Str::lower(Str::random(12))] + $fields);
            $probeId = Payload::int($created['id'] ?? null);
            if ($probeId === null) {
                throw self::refused(self::NOT_CREATED);
            }
            try {
                $api->testContainer($probeId);
            } catch (EngineValidationException $e) {
                throw self::refused(self::testFailure($fields['driver'], $e));
            }
        } catch (EngineValidationException $e) {
            throw self::refused(EngineErrors::message($e));
        } finally {
            if ($probeId !== null) {
                try {
                    $api->deleteContainer($probeId);
                } catch (EngineException $e) {
                    report($e);
                }
            }
        }
    }

    /**
     * A refused login or an unreachable server in words the owner can act on;
     * any other failure is the storage's own error, without the driver, host
     * and location the Engine puts first.
     */
    private static function testFailure(string $driver, EngineValidationException $e): string
    {
        return match (StoreTestFailure::kind($e->getMessage())) {
            StoreTestFailure::LOGIN_REFUSED => $driver === 's3' ? self::KEYS_REFUSED : self::LOGIN_REFUSED,
            StoreTestFailure::UNREACHABLE => self::UNREACHABLE,
            default => StoreTestFailure::reason(EngineErrors::message($e)),
        };
    }

    /**
     * A container of the same directory, also one an earlier save made under
     * another spelling of it.
     *
     * @return array<string, mixed>|null
     */
    private function existingLocal(BackupsApi $api, string $location): ?array
    {
        $location = LocalStorePath::normalize($location);
        foreach ($api->containers() as $container) {
            if (($container['driver'] ?? null) === 'local'
                && LocalStorePath::normalize(Payload::string($container['location'] ?? '')) === $location) {
                return $container;
            }
        }

        return null;
    }

    /**
     * Move the schedules off a container this panel made, to the store new
     * backups go to now, then delete it.
     *
     * @return array{id: int, container: string, reason: string|null}
     */
    private function release(BackupsApi $api, int $id): array
    {
        $to = SettingsBackupDestination::resolve($api->containers(), $this->defaults->storeId());
        if ($to !== null && $to !== (string) $id) {
            $this->schedules->move($api, $this->engineId(), $id, $to);
        }

        return $this->discard($api, $id);
    }

    /**
     * Delete a container this panel made, and forget it once it is gone. The
     * Engine's 409 keeps one a schedule or a backup still uses; a container
     * that is already gone counts as deleted.
     *
     * @return array{id: int, container: string, reason: string|null}
     */
    private function discard(BackupsApi $api, int $id): array
    {
        try {
            $api->deleteContainer($id);
        } catch (EngineException $e) {
            // The Engine can remove the container and still fail the answer (a
            // 404 for an id that is gone, or a 500 after its row went).
            if ($this->listed($api, $id)) {
                $inUse = $e instanceof EngineRequestException && $e->engineStatus === 409;
                if (! $inUse) {
                    report($e);
                }

                return ['id' => $id, 'container' => 'kept', 'reason' => $inUse ? 'in_use' : 'error'];
            }
        }
        $this->defaults->forgetCreatedStore($id);

        return ['id' => $id, 'container' => 'deleted', 'reason' => null];
    }

    private function listed(BackupsApi $api, int $id): bool
    {
        try {
            foreach ($api->containers() as $container) {
                if (Payload::int($container['id'] ?? null) === $id) {
                    return true;
                }
            }
        } catch (EngineException $e) {
            // An Engine that cannot be asked may still hold the container.
            report($e);

            return true;
        }

        return false;
    }

    /**
     * The Engine's container fields for the validated store payload; empty
     * credentials are dropped, the Engine takes only what is set.
     *
     * @param  array{driver: string, location: string, credentials?: array<string, string|int|bool|null>|null}  $store
     * @return array{driver: 'local'|'s3'|'ftp'|'ftps'|'sftp', location: string, credentials?: array<string, string|int|bool>}
     */
    private function fields(array $store): array
    {
        $driver = match ($store['driver']) {
            's3' => 's3',
            'ftp' => 'ftp',
            'ftps' => 'ftps',
            'sftp' => 'sftp',
            default => 'local',
        };
        if ($driver === 'local') {
            return ['driver' => 'local', 'location' => $store['location']];
        }

        $credentials = [];
        foreach ($store['credentials'] ?? [] as $key => $value) {
            if ($value !== null && $value !== '') {
                $credentials[$key] = $value;
            }
        }

        return ['driver' => $driver, 'location' => $store['location'], 'credentials' => $credentials];
    }

    /**
     * @template T
     *
     * @param  callable(): T  $change
     * @return T
     */
    private function exclusively(callable $change): mixed
    {
        $lock = Cache::lock(self::LOCK, self::LOCK_SECONDS);
        try {
            $lock->block(max(0, Payload::int(config('community.backup_store_wait')) ?? 30));
        } catch (LockTimeoutException) {
            abort(409, self::BUSY);
        }

        try {
            $this->defaults->reload();

            return $change();
        } finally {
            $lock->release();
        }
    }

    private static function refused(string $message): ValidationException
    {
        return ValidationException::withMessages(['store' => [$message]]);
    }

    private function api(): BackupsApi
    {
        return new BackupsApi($this->engines->forEngine($this->engineId()));
    }

    private function engineId(): int
    {
        return $this->engines->defaultEngineId();
    }
}
