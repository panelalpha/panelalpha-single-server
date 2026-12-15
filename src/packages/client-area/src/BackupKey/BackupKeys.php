<?php

namespace PanelAlpha\ClientArea\BackupKey;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use PanelAlpha\ClientArea\Models\BackupKeyEngineState;
use PanelAlpha\ClientArea\Support\DemoMode;
use PanelAlpha\ClientArea\Support\EngineText;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Api\BackupKeyApi;
use PanelAlpha\EngineClient\Contracts\BackupKeySupplier;
use PanelAlpha\EngineClient\Contracts\EngineResolver;
use PanelAlpha\EngineClient\EngineClient;
use PanelAlpha\EngineClient\EngineFeatures;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineNotConfiguredException;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;
use PanelAlpha\EngineClient\Exceptions\EngineWriteRefusedException;
use PanelAlpha\EngineClient\Support\BackupKeyState;
use PanelAlpha\EngineClient\Support\StoredBackupRefusal;

/**
 * The panel's backup key, in every edition: one key the panel makes and
 * keeps ({@see BackupKeyVault}) and gives to every Engine it manages, which
 * seal the secret values of their backup and template manifests with it
 * ({@see EngineFeatures::BACKUP_MANIFEST_KEY}). Because the panel owns the
 * key, any of its Engines restores what another one wrote. The archives
 * beside the manifest are not encrypted.
 *
 * - **Made by an explicit action** ({@see enable()}): the administrator must
 *   keep a copy outside the panel ({@see export()}), since a manifest sealed
 *   with a key nobody holds cannot be restored.
 * - **Every Engine or none.** An Engine without the feature refuses a sealed
 *   manifest, so the key is first given out only when every Engine lists the
 *   feature ({@see STATE_WAITING} until then). An older Engine added later is
 *   not given the key and is named in a warning.
 * - **Kept in step** ({@see sync()}): an Engine that lacks a key, holds
 *   another one as current or can no longer open its keys is given them
 *   again. An Engine without {@see EngineFeatures::BACKUP_KEY_READING_ONLY}
 *   makes every key it is given current, so there the current key is set
 *   once more, last.
 * - **Rotated, never switched off** ({@see rotate()}): the replaced key stays
 *   for reading; disabling would leave new backups plain and drop the key the
 *   sealed ones need. An earlier key nothing needs is removed with {@see forget()}.
 * - **Recovered by import** ({@see import()}) of the exported key or recovery file.
 * - **Supplied on demand** ({@see supply()}): an Engine that refuses a restore
 *   with 409 `backup_key_mismatch` is given the key it names, when the panel
 *   keeps it, and the call is sent once more.
 *
 * On a demo panel every action is refused before anything is stored
 * ({@see DemoMode}).
 *
 * **One change at a time** ({@see self::LOCK}): the key set is one setting,
 * read, changed and written back, so parallel changes would lose keys. A
 * change waits for the running one; one that waits too long is refused with
 * a 409 `backup_keys_busy` ({@see BackupKeyRefusal::KEYS_BUSY}).
 */
final class BackupKeys implements BackupKeySupplier
{
    /** No key was made. */
    public const string STATE_OFF = 'off';

    /** A key exists; an Engine that cannot read sealed manifests keeps it from being given out. */
    public const string STATE_WAITING = 'waiting';

    /** The Engines were given the key and seal with it. */
    public const string STATE_ACTIVE = 'active';

    /** The panel cannot open its stored keys (its app key changed). */
    public const string STATE_UNREADABLE = 'unreadable';

    /** The cache lock every change to the key set holds ({@see self::exclusively()}). */
    public const string LOCK = 'client-area:backup-key:change';

    /** Long enough for a sync that waits on every Engine's timeout; released as soon as the change ends. */
    private const int LOCK_SECONDS = 600;

    public function __construct(
        private readonly BackupKeyVault $vault,
        private readonly EngineResolver $engines,
    ) {}

    public function state(): string
    {
        return match (true) {
            $this->vault->unreadable() => self::STATE_UNREADABLE,
            $this->vault->currentFingerprint() === null => self::STATE_OFF,
            $this->vault->activatedAt() === null => self::STATE_WAITING,
            default => self::STATE_ACTIVE,
        };
    }

    /**
     * Make the panel's backup key and give it to the Engines (or wait for the
     * ones that cannot take it yet).
     *
     * @throws BackupKeyRefusal when a key exists already or the stored ones cannot be read
     */
    public function enable(): void
    {
        DemoMode::refuse();
        $this->exclusively(function (): void {
            if ($this->vault->unreadable()) {
                throw new BackupKeyRefusal(BackupKeyRefusal::KEYS_UNREADABLE);
            }
            if ($this->vault->currentFingerprint() !== null) {
                throw new BackupKeyRefusal(BackupKeyRefusal::ALREADY_ENABLED);
            }
            $this->vault->makeCurrent(BackupKey::generate());
            $this->syncEngines();
        });
    }

    /**
     * A new current key; the replaced one is kept for reading, in the panel
     * and on every Engine.
     *
     * @throws BackupKeyRefusal without a key, or with as many keys as an Engine holds
     */
    public function rotate(): void
    {
        DemoMode::refuse();
        $this->exclusively(function (): void {
            if ($this->vault->currentFingerprint() === null) {
                throw new BackupKeyRefusal($this->vault->unreadable() ? BackupKeyRefusal::KEYS_UNREADABLE : BackupKeyRefusal::NOT_ENABLED);
            }
            $this->vault->makeCurrent(BackupKey::generate());
            $this->syncEngines();
        });
    }

    /**
     * Take a key that was exported earlier: the key itself (base64) or the
     * whole recovery file ({@see export()}). On a panel without a key the
     * pasted current key becomes the panel's; on a panel with one every pasted
     * key is kept as an earlier key, for reading what was sealed with it.
     *
     * @return array{fingerprint: string, role: string, added: list<string>, engines: list<array{engine_id: int, role: string}>}
     *                                                                                                                         the pasted current key, what it became (`current`, `earlier`, or `held` when the panel had it), every
     *                                                                                                                         fingerprint added, and the Engines that already held the key before this
     *
     * @throws BackupKeyRefusal for anything but a key or a recovery file, or more keys than an Engine holds
     */
    public function import(#[\SensitiveParameter] string $pasted): array
    {
        DemoMode::refuse();
        $parsed = self::parse($pasted);

        return $this->exclusively(fn (): array => $this->importParsed($parsed));
    }

    /**
     * @param  array{current: BackupKey, earlier: array<string, array{key: BackupKey, created_at: string|null}>}  $parsed
     * @return array{fingerprint: string, role: string, added: list<string>, engines: list<array{engine_id: int, role: string}>}
     */
    private function importParsed(array $parsed): array
    {
        $main = $parsed['current'];
        $fingerprint = $main->fingerprint();
        $holding = $this->enginesHolding($fingerprint);

        $before = array_column($this->vault->described(), 'fingerprint');
        $incoming = array_unique([$fingerprint, ...array_map('strval', array_keys($parsed['earlier']))]);
        if (count(array_unique([...$before, ...$incoming])) > BackupKeyVault::MAX_KEYS) {
            throw BackupKeyRefusal::full();
        }

        $hadCurrent = $this->vault->currentFingerprint() !== null;
        $role = match (true) {
            in_array($fingerprint, $before, true) => 'held',
            $hadCurrent => 'earlier',
            default => 'current',
        };
        foreach ($parsed['earlier'] as $entry) {
            $this->vault->keep($entry['key'], $entry['created_at']);
        }
        if ($role === 'current') {
            $this->vault->makeCurrent($main);
            // Whoever pasted the panel's key holds a copy of it: no reminder to export it.
            $this->vault->recordExport(null);
        } else {
            $this->vault->keep($main);
        }
        $this->syncEngines();

        return [
            'fingerprint' => $fingerprint,
            'role' => $role,
            'added' => array_values(array_diff(array_column($this->vault->described(), 'fingerprint'), $before)),
            'engines' => $holding,
        ];
    }

    /**
     * Remove an earlier key from the panel and from every Engine: what was
     * sealed with it can no longer be restored. The current key stays.
     *
     * An earlier key an Engine holds but the panel does not
     * ({@see self::knows()}: the `unknown_keys` warning, which nothing in the
     * panel could clear) is removed from the Engines the same way.
     *
     * A key that still protects backups or templates, as `$usage` counts
     * them, is refused like the current one: they could no longer be
     * restored. Counted outside the lock: the count asks every Engine.
     *
     * @param  (Closure(string): array<string, mixed>)|null  $usage
     *
     * @throws BackupKeyRefusal for the current key, one still protecting something, or one neither the panel nor an Engine keeps
     */
    public function forget(string $fingerprint, ?Closure $usage = null): void
    {
        DemoMode::refuse();
        if ($usage !== null && $this->knows($fingerprint) && $this->vault->currentFingerprint() !== $fingerprint) {
            $counted = $usage($fingerprint);
            if ((Payload::int($counted['backups'] ?? null) ?? 0) + (Payload::int($counted['templates'] ?? null) ?? 0) > 0) {
                throw new BackupKeyRefusal(BackupKeyRefusal::KEY_IN_USE, 'fingerprint');
            }
        }
        $this->exclusively(fn () => $this->forgetKnown($fingerprint));
    }

    /**
     * Whether a removal or the count of what needs a key
     * ({@see EngineBackupKeyUsage}) can name this fingerprint: a key the panel
     * keeps, or an earlier key an Engine last said it holds. Both answer 404
     * for anything else.
     */
    public function knows(string $fingerprint): bool
    {
        if (! BackupKey::isFingerprint($fingerprint)) {
            return false;
        }

        return $this->vault->holds($fingerprint) || $this->enginesListing($fingerprint) !== [];
    }

    /**
     * The Engines whose last answer lists the fingerprint as an earlier key.
     *
     * @return list<int>
     */
    private function enginesListing(string $fingerprint): array
    {
        $engines = [];
        foreach (BackupKeyEngineState::query()->get() as $row) {
            if (in_array($fingerprint, $row->earlier ?? [], true)) {
                $engines[] = (int) $row->engine_id;
            }
        }

        return $engines;
    }

    private function forgetKnown(string $fingerprint): void
    {
        $panels = $this->vault->holds($fingerprint);
        if (! $panels && ! $this->knows($fingerprint)) {
            throw new BackupKeyRefusal(BackupKeyRefusal::KEY_NOT_FOUND, 'fingerprint');
        }
        if ($this->vault->currentFingerprint() === $fingerprint) {
            throw new BackupKeyRefusal(BackupKeyRefusal::KEY_IS_CURRENT, 'fingerprint');
        }
        if ($panels) {
            $this->vault->drop($fingerprint);
        }
        foreach ($panels ? $this->engineIds() : array_values(array_intersect($this->engineIds(), $this->enginesListing($fingerprint))) as $engineId) {
            try {
                $api = new BackupKeyApi($this->engines->forEngine($engineId));
                if ($api->available()) {
                    $this->record($engineId, $api->forget($fingerprint));
                }
            } catch (EngineException|EngineValidationException $e) {
                // Gone already (404 `backup_key_not_found`), or an Engine to ask again by hand: the panel's copy is gone either way.
                if (! BackupKeyApi::isUnknown($e)) {
                    $this->recordError($engineId, $e);
                }
            }
        }
    }

    /**
     * The keys themselves, for the recovery file: the one answer that holds a
     * key. Only the routes behind a password confirmation call it.
     *
     * @return array{format: string, version: int, exported_at: string, current: array{fingerprint: string, key: string, created_at: string|null}, earlier: list<array{fingerprint: string, key: string, created_at: string|null}>}
     *
     * It is noted when, by whom and for which current key it was read
     * ({@see BackupKeyVault::recordExport()}), so the settings stop reminding
     * that the key was never exported; a rotation brings the reminder back.
     *
     * @param  string|null  $by  who asked (an e-mail or a name), for the record
     *
     * @throws BackupKeyRefusal without a key
     */
    public function export(?string $by = null): array
    {
        $current = null;
        $earlier = [];
        $keys = $this->vault->all();
        foreach ($this->vault->described() as $entry) {
            $key = $keys[$entry['fingerprint']] ?? null;
            if ($key === null) {
                continue;
            }
            $exported = ['fingerprint' => $entry['fingerprint'], 'key' => $key->encoded(), 'created_at' => $entry['created_at']];
            if ($entry['current']) {
                $current = $exported;
            } else {
                $earlier[] = $exported;
            }
        }
        if ($current === null) {
            throw new BackupKeyRefusal($this->vault->unreadable() ? BackupKeyRefusal::KEYS_UNREADABLE : BackupKeyRefusal::NOT_ENABLED);
        }

        // The reminder to keep a copy goes until the next rotation.
        $this->vault->recordExport($by);

        return [
            'format' => self::RECOVERY_FORMAT,
            'version' => 1,
            'exported_at' => Carbon::now()->toIso8601ZuluString(),
            'current' => $current,
            'earlier' => $earlier,
        ];
    }

    /** What marks a recovery file. */
    public const string RECOVERY_FORMAT = 'panelalpha-backup-key';

    /**
     * Bring every Engine in step with the panel's keys. Nothing is sent
     * without a key, on a demo panel, or while an Engine that cannot read
     * sealed manifests keeps the key from being given out for the first time.
     */
    public function sync(): void
    {
        $this->exclusively(fn () => $this->syncEngines());
    }

    /**
     * Run one change to the key set while no other one runs ({@see self::LOCK}).
     *
     * @template T
     *
     * @param  callable(): T  $change
     * @return T
     *
     * @throws BackupKeyRefusal `backup_keys_busy` when the change running did not end in time
     */
    private function exclusively(callable $change): mixed
    {
        try {
            return Cache::lock(self::LOCK, self::LOCK_SECONDS)->block(max(0, Payload::int(config('client-area.backup_key_change_wait')) ?? 30), function () use ($change): mixed {
                // The keys this request read before it waited for the lock may predate the change that held it.
                $this->vault->reload();

                return $change();
            });
        } catch (LockTimeoutException) {
            throw new BackupKeyRefusal(BackupKeyRefusal::KEYS_BUSY);
        }
    }

    private function syncEngines(): void
    {
        $engineIds = $this->engineIds();
        BackupKeyEngineState::query()->whereNotIn('engine_id', $engineIds)->delete();
        if ($this->vault->currentFingerprint() === null) {
            return;
        }

        if ($this->vault->activatedAt() === null && $engineIds !== [] && $this->enginesWithoutSupport() === []) {
            if (DemoMode::on()) {
                return;
            }
            $this->vault->activate();
        }
        $push = $this->vault->activatedAt() !== null && ! DemoMode::on();
        foreach ($engineIds as $engineId) {
            $this->syncEngine($engineId, $push);
        }
    }

    /**
     * The Engines that cannot take a backup key or read a sealed manifest.
     *
     * @return list<int>
     */
    public function enginesWithoutSupport(): array
    {
        return array_values(array_filter($this->engineIds(), fn (int $engineId): bool => ! $this->supports($engineId)));
    }

    public function supply(EngineClient $engine, string $fingerprint): bool
    {
        // While the panel waits for an Engine no Engine is given a key: it would start sealing with it.
        if (DemoMode::on() || $this->vault->activatedAt() === null) {
            return false;
        }
        $key = $this->vault->find($fingerprint);
        $current = $this->vault->current();
        if ($key === null || $current === null) {
            return false;
        }
        $engineId = $engine->connection()->id;
        try {
            $api = new BackupKeyApi($engine);
            if (! $api->available()) {
                return false;
            }
            if ($current->fingerprint() === $fingerprint) {
                $state = $api->set($key->encoded());
            } elseif ($api->keepsForReading()) {
                // One call: the key joins the earlier ones and the Engine's current key is not touched.
                $state = $api->keep($key->encoded());
            } else {
                // This Engine makes every key it is given its current one: the panel's current key goes back on top.
                $api->set($key->encoded());
                $state = $api->set($current->encoded());
            }
            $this->record($engineId, $state);

            return $state->holds($fingerprint);
        } catch (EngineWriteRefusedException) {
            return false;
        } catch (EngineException|EngineValidationException $e) {
            $this->recordError($engineId, $e);

            return false;
        }
    }

    /**
     * The settings page: the state, the keys by fingerprint and every Engine
     * as it last answered. Never a key.
     *
     * @return array{state: string, fingerprint: string|null, created_at: string|null, exported_at: string|null, exported_by: string|null, export_needed: bool, activated_at: string|null, earlier: list<array{fingerprint: string, created_at: string|null}>, keys_held: int, max_keys: int, engine_feature: string, engines: list<array<string, mixed>>, engines_waiting: list<int>, warnings: list<string>}
     */
    public function status(): array
    {
        $state = $this->state();
        $current = null;
        $earlier = [];
        foreach ($this->vault->described() as $entry) {
            if ($entry['current']) {
                $current = $entry;
            } else {
                $earlier[] = ['fingerprint' => $entry['fingerprint'], 'created_at' => $entry['created_at']];
            }
        }
        $held = array_column($this->vault->described(), 'fingerprint');
        $rows = BackupKeyEngineState::query()->get()->keyBy('engine_id');

        $engines = [];
        $waiting = [];
        $warnings = [];
        foreach ($this->engineIds() as $engineId) {
            $supported = $this->supports($engineId);
            $row = $rows->get($engineId);
            $engineKeys = $row === null || ! $supported ? [] : array_values(array_unique(array_filter([$row->fingerprint, ...($row->earlier ?? [])])));
            $unknown = array_values(array_diff($engineKeys, $held));
            $missing = $row === null || ! $supported ? [] : array_values(array_diff($held, $engineKeys));
            $status = match (true) {
                ! $supported => 'outdated',
                $state !== self::STATE_ACTIVE => 'waiting',
                $row === null => 'pending',
                $row->error_code !== null => 'error',
                $row->checked_at === null => 'pending',
                $row->unreadable => 'unreadable',
                $current !== null && $row->fingerprint === $current['fingerprint'] && $missing === [] => 'in_sync',
                default => 'out_of_sync',
            };
            if (! $supported) {
                $waiting[] = $engineId;
            }
            if ($state === self::STATE_ACTIVE && $status !== 'in_sync') {
                $warnings[] = $supported ? 'engines_out_of_sync' : 'engines_outdated';
            }
            if ($unknown !== []) {
                $warnings[] = 'unknown_keys';
            }
            $engines[] = [
                'engine_id' => $engineId,
                'supported' => $supported,
                'status' => $status,
                // What does not work on this Engine while it is out of step; null when nothing is wrong.
                'notice' => $state === self::STATE_ACTIVE ? self::noticeFor($status) : null,
                'fingerprint' => $supported ? $row?->fingerprint : null,
                'set_at' => $supported ? $row?->set_at?->toIso8601ZuluString() : null,
                'earlier' => $supported ? ($row->earlier ?? []) : [],
                'unknown_keys' => $unknown,
                'missing_keys' => $state === self::STATE_ACTIVE ? $missing : [],
                'unreadable' => $supported && $row !== null && $row->unreadable,
                'error_code' => $supported ? $row?->error_code : null,
                'error' => $supported ? $row?->error : null,
                'checked_at' => $row?->checked_at?->toIso8601ZuluString(),
                'synced_at' => $row?->synced_at?->toIso8601ZuluString(),
            ];
        }

        $exported = $this->vault->exported();
        // The current key exists in the panel alone until its recovery file was exported.
        $exportNeeded = $current !== null && $exported === null;
        if ($exportNeeded) {
            array_unshift($warnings, 'export_needed');
        }

        return [
            'state' => $state,
            'fingerprint' => $current['fingerprint'] ?? null,
            'created_at' => $current['created_at'] ?? null,
            'exported_at' => $exported['at'] ?? null,
            'exported_by' => $exported['by'] ?? null,
            'export_needed' => $exportNeeded,
            'activated_at' => $this->vault->activatedAt(),
            'earlier' => array_reverse($earlier),
            'keys_held' => count($held),
            'max_keys' => BackupKeyVault::MAX_KEYS,
            'engine_feature' => EngineFeatures::BACKUP_MANIFEST_KEY,
            'engines' => $engines,
            'engines_waiting' => $waiting,
            'warnings' => array_values(array_unique($warnings)),
        ];
    }

    /**
     * What to tell the administrator about one Engine beside its row and on
     * its page: null while the panel has given out no key or the Engine is in
     * step, else its status and what does not work there. An Engine that
     * cannot read a sealed manifest is only warned about: services are still
     * placed on it and templates still offered.
     *
     * @return array{status: string, message: string}|null
     */
    public function engineNotice(int $engineId): ?array
    {
        if ($this->state() !== self::STATE_ACTIVE) {
            return null;
        }
        foreach ($this->status()['engines'] as $engine) {
            $notice = Payload::nullableString($engine['notice'] ?? null);
            if (($engine['engine_id'] ?? null) === $engineId && $notice !== null) {
                return ['status' => Payload::string($engine['status'] ?? ''), 'message' => $notice];
            }
        }

        return null;
    }

    private static function noticeFor(string $status): ?string
    {
        return match ($status) {
            'outdated' => Payload::string(__('client-area::backup_key.notice.outdated')),
            'unreadable' => Payload::string(__('client-area::backup_key.notice.unreadable')),
            'out_of_sync', 'error', 'pending' => Payload::string(__('client-area::backup_key.notice.out_of_sync')),
            default => null,
        };
    }

    /**
     * What a refused restore or template install reads as, for a 409
     * `backup_key_mismatch` the panel could not heal: the fingerprint the
     * Engine named, where it named one.
     */
    public static function mismatchMessage(?string $fingerprint, bool $forAdmin = false): string
    {
        $key = 'client-area::backup_key.mismatch'.($forAdmin ? '_admin' : '');

        return Payload::string($fingerprint === null || ! BackupKey::isFingerprint($fingerprint)
            ? __($key.'_unknown')
            : __($key, ['fingerprint' => $fingerprint]));
    }

    /**
     * The fingerprint a failed task's sentence names for `backup_key_mismatch`
     * (the task carries the code and the Engine's sentence, no field for it).
     *
     * Engine: core/app/Lib/Backup/Stored/StoredBackup.php:90-91.
     */
    public static function fingerprintIn(?string $sentence): ?string
    {
        return $sentence !== null && preg_match('/backup key ([0-9a-f]{16})\b/', $sentence, $match) === 1 ? $match[1] : null;
    }

    private function syncEngine(int $engineId, bool $push): void
    {
        try {
            $api = new BackupKeyApi($this->engines->forEngine($engineId));
        } catch (EngineNotConfiguredException $e) {
            $this->recordError($engineId, $e);

            return;
        }
        if (! $api->available()) {
            BackupKeyEngineState::query()->updateOrCreate(['engine_id' => $engineId], [
                'supported' => false, 'fingerprint' => null, 'set_at' => null, 'earlier' => null,
                'unreadable' => false, 'error_code' => null, 'error' => null,
            ]);

            return;
        }

        try {
            $state = $api->show();
            $this->record($engineId, $state);
            if ($push) {
                $this->record($engineId, $this->give($api, $state));
            }
        } catch (EngineWriteRefusedException) {
            // A demo panel changes no Engine.
        } catch (EngineException|EngineValidationException $e) {
            $this->recordError($engineId, $e);
        }
    }

    /**
     * Set what the Engine lacks: the current key first, so it lands even on
     * an Engine with little room, then each earlier key it does not read
     * with, oldest first. Where the Engine takes a key for reading only
     * ({@see BackupKeyApi::keepsForReading()}) each earlier key is one call
     * that leaves its current key alone. An Engine without that makes each
     * one its current key, so the current key is set once more after them.
     */
    private function give(BackupKeyApi $api, BackupKeyState $state): BackupKeyState
    {
        $keys = $this->vault->all();
        $currentFingerprint = $this->vault->currentFingerprint();
        $current = $currentFingerprint === null ? null : ($keys[$currentFingerprint] ?? null);
        if ($current === null) {
            return $state;
        }
        if ($state->unreadable || $state->fingerprint !== $currentFingerprint) {
            $state = $api->set($current->encoded());
        }
        $readingOnly = $api->keepsForReading();
        $replaced = false;
        foreach ($keys as $fingerprint => $key) {
            $fingerprint = (string) $fingerprint;
            if ($fingerprint === $currentFingerprint || $state->holds($fingerprint)) {
                continue;
            }
            if ($readingOnly) {
                $state = $api->keep($key->encoded());
            } else {
                $state = $api->set($key->encoded());
                $replaced = true;
            }
        }

        return $replaced ? $api->set($current->encoded()) : $state;
    }

    private function record(int $engineId, BackupKeyState $state): void
    {
        $inStep = ! $state->unreadable && $state->fingerprint !== null && $state->fingerprint === $this->vault->currentFingerprint();
        $values = [
            'supported' => true,
            'fingerprint' => $state->fingerprint,
            'set_at' => $state->setAt === null ? null : Carbon::parse($state->setAt),
            'earlier' => array_column($state->earlier, 'fingerprint'),
            'unreadable' => $state->unreadable,
            'error_code' => null,
            'error' => null,
            'checked_at' => Carbon::now(),
        ];
        if ($inStep) {
            $values['synced_at'] = Carbon::now();
        }
        BackupKeyEngineState::query()->updateOrCreate(['engine_id' => $engineId], $values);
    }

    /** The reason only, in the panel's words where it has them; never a request body. */
    private function recordError(int $engineId, EngineException|EngineValidationException $e): void
    {
        [$code, $message] = match (true) {
            $e instanceof EngineNotConfiguredException => ['not_configured', __('client-area::backup_key.engine.not_configured')],
            BackupKeyApi::isFull($e) => [BackupKeyApi::KEYS_FULL, __('client-area::backup_key.engine.backup_keys_full')],
            $e instanceof EngineRequestException, $e instanceof EngineValidationException => [
                StoredBackupRefusal::code($e) ?? 'refused',
                __('client-area::backup_key.engine.refused', ['error' => EngineText::sanitize($e->getMessage())]),
            ],
            default => ['unreachable', __('client-area::backup_key.engine.unreachable')],
        };
        BackupKeyEngineState::query()->updateOrCreate(['engine_id' => $engineId], [
            'supported' => $e instanceof EngineNotConfiguredException ? false : true,
            'error_code' => $code,
            'error' => Payload::string($message),
        ]);
    }

    /**
     * The Engines that held the key before the panel did anything, with what
     * it is there: a pasted key that an Engine names proves it is the right one.
     *
     * @return list<array{engine_id: int, role: string}>
     */
    private function enginesHolding(string $fingerprint): array
    {
        $holding = [];
        foreach ($this->engineIds() as $engineId) {
            try {
                $api = new BackupKeyApi($this->engines->forEngine($engineId));
                if (! $api->available()) {
                    continue;
                }
                $state = $api->show();
            } catch (EngineException|EngineValidationException) {
                continue;
            }
            if ($state->holds($fingerprint)) {
                $holding[] = ['engine_id' => $engineId, 'role' => $state->fingerprint === $fingerprint ? 'current' : 'earlier'];
            }
        }

        return $holding;
    }

    /**
     * @return array{current: BackupKey, earlier: array<string, array{key: BackupKey, created_at: string|null}>}
     *
     * @throws BackupKeyRefusal
     */
    private static function parse(#[\SensitiveParameter] string $pasted): array
    {
        $pasted = trim($pasted);
        try {
            if (! str_starts_with($pasted, '{')) {
                return ['current' => BackupKey::fromBase64($pasted), 'earlier' => []];
            }
            $file = Payload::object(json_decode($pasted, true));
            if (($file['format'] ?? null) !== self::RECOVERY_FORMAT) {
                throw new InvalidArgumentException('Not a recovery file.');
            }
            // A version this panel does not write, or an `earlier` that is not a
            // list of keys (a damaged file), would lose keys silently.
            if (($file['version'] ?? null) !== 1) {
                throw new InvalidArgumentException('Not a recovery file this panel reads.');
            }
            $listed = $file['earlier'] ?? [];
            if (! is_array($listed) || ! array_is_list($listed)) {
                throw new InvalidArgumentException('The earlier keys are not a list.');
            }
            $current = BackupKey::fromBase64(Payload::string(Payload::object($file['current'] ?? null)['key'] ?? ''));
            $earlier = [];
            foreach ($listed as $entry) {
                if (! is_array($entry) || array_is_list($entry)) {
                    throw new InvalidArgumentException('An earlier key is not a key.');
                }
                $key = BackupKey::fromBase64(Payload::string($entry['key'] ?? ''));
                if ($key->fingerprint() !== $current->fingerprint()) {
                    $earlier[$key->fingerprint()] = ['key' => $key, 'created_at' => Payload::nullableString($entry['created_at'] ?? null)];
                }
            }

            return ['current' => $current, 'earlier' => $earlier];
        } catch (InvalidArgumentException) {
            throw new BackupKeyRefusal(BackupKeyRefusal::KEY_INVALID);
        }
    }

    private function supports(int $engineId): bool
    {
        try {
            return EngineFeatures::supports($this->engines->forEngine($engineId), EngineFeatures::BACKUP_MANIFEST_KEY);
        } catch (EngineNotConfiguredException) {
            return false;
        }
    }

    /**
     * @return list<int>
     */
    private function engineIds(): array
    {
        $ids = $this->engines->engineIds();
        sort($ids);

        return $ids;
    }
}
