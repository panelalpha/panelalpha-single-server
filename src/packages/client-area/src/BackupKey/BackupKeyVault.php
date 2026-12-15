<?php

namespace PanelAlpha\ClientArea\BackupKey;

use Illuminate\Support\Carbon;
use InvalidArgumentException;
use PanelAlpha\ClientArea\Contracts\PanelSettings;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * Where the panel keeps its backup keys: the current one every Engine seals
 * with, and the earlier ones still needed to restore. One panel setting
 * ({@see SETTING}) holds them, encrypted at rest with the app key; the current
 * key's fingerprint is kept in plain ({@see FINGERPRINT_SETTING}), so a panel
 * whose app key changed can tell "my keys no longer open" ({@see unreadable()})
 * from "no key was ever made" and never makes a new one over them.
 *
 * Only {@see current()}, {@see find()} and {@see all()} answer a key, read by
 * the sync to the Engines and the guarded export alone.
 */
final class BackupKeyVault
{
    /** The encrypted setting: `{current, keys: {<fingerprint>: {key, created_at}}}`. */
    public const string SETTING = 'backup-key.keys';

    /** The current key's fingerprint, in plain. */
    public const string FINGERPRINT_SETTING = 'backup-key.fingerprint';

    /** When the Engines were first given the key (ISO 8601); unset while the panel waits for an Engine. */
    public const string ACTIVATED_SETTING = 'backup-key.activated-at';

    /**
     * The last export of the recovery file, in plain: `{fingerprint, at, by}`,
     * the current key's fingerprint then, when, and who asked. No key.
     */
    public const string EXPORTED_SETTING = 'backup-key.exported';

    /** The current key and the earlier ones together: what one Engine holds at most. */
    public const int MAX_KEYS = 16;

    public function __construct(private readonly PanelSettings $settings)
    {
        // Sealed from the first write on, whoever asks for the vault first.
        $settings->encryptAtRest(self::SETTING);
    }

    public function current(): ?BackupKey
    {
        $stored = $this->stored();

        return $stored['current'] === null ? null : self::key($stored, $stored['current']);
    }

    public function find(string $fingerprint): ?BackupKey
    {
        return self::key($this->stored(), $fingerprint);
    }

    public function holds(string $fingerprint): bool
    {
        return isset($this->stored()['keys'][$fingerprint]);
    }

    public function currentFingerprint(): ?string
    {
        return $this->stored()['current'];
    }

    /**
     * Every key by fingerprint, the earlier ones oldest first and the current
     * one last: the order they are set on an Engine in, so the last one set
     * is its current key.
     *
     * @return array<string, BackupKey>
     */
    public function all(): array
    {
        $stored = $this->stored();
        $keys = [];
        foreach ($this->described() as $entry) {
            $key = self::key($stored, $entry['fingerprint']);
            if ($key !== null) {
                $keys[$entry['fingerprint']] = $key;
            }
        }

        return $keys;
    }

    /**
     * The keys held, never a key: the earlier ones oldest first, the current one last.
     *
     * @return list<array{fingerprint: string, created_at: string|null, current: bool}>
     */
    public function described(): array
    {
        $stored = $this->stored();
        $entries = [];
        foreach ($stored['keys'] as $fingerprint => $entry) {
            $fingerprint = (string) $fingerprint;
            $entries[] = ['fingerprint' => $fingerprint, 'created_at' => $entry['created_at'], 'current' => $fingerprint === $stored['current']];
        }
        usort($entries, static fn (array $a, array $b): int => [$a['current'], $a['created_at'] ?? ''] <=> [$b['current'], $b['created_at'] ?? '']);

        return $entries;
    }

    public function count(): int
    {
        return count($this->stored()['keys']);
    }

    /**
     * Whether keys are stored that the panel can no longer open (its app key
     * changed): the fingerprint is on record and the keys are not readable.
     */
    public function unreadable(): bool
    {
        $fingerprint = $this->settings->get(self::FINGERPRINT_SETTING);

        return $fingerprint !== null && $fingerprint !== '' && $this->stored()['keys'] === [];
    }

    /**
     * Make a key the current one; the key it replaces stays as an earlier key.
     *
     * @throws BackupKeyRefusal when it would be one more than {@see MAX_KEYS}
     */
    public function makeCurrent(BackupKey $key): void
    {
        $stored = $this->stored();
        $fingerprint = $key->fingerprint();
        if (! isset($stored['keys'][$fingerprint]) && count($stored['keys']) >= self::MAX_KEYS) {
            throw BackupKeyRefusal::full();
        }
        $stored['keys'][$fingerprint] ??= ['key' => $key->encoded(), 'created_at' => Carbon::now()->toIso8601ZuluString()];
        $stored['current'] = $fingerprint;
        $this->write($stored);
    }

    /**
     * Keep a key for reading only, beside the current one.
     *
     * @throws BackupKeyRefusal when it would be one more than {@see MAX_KEYS}
     */
    public function keep(BackupKey $key, ?string $createdAt = null): void
    {
        $stored = $this->stored();
        $fingerprint = $key->fingerprint();
        if (isset($stored['keys'][$fingerprint])) {
            return;
        }
        if (count($stored['keys']) >= self::MAX_KEYS) {
            throw BackupKeyRefusal::full();
        }
        $stored['keys'][$fingerprint] = ['key' => $key->encoded(), 'created_at' => $createdAt ?? Carbon::now()->toIso8601ZuluString()];
        $this->write($stored);
    }

    /** Drop an earlier key. The current key is never dropped here. */
    public function drop(string $fingerprint): void
    {
        $stored = $this->stored();
        if ($stored['current'] === $fingerprint || ! isset($stored['keys'][$fingerprint])) {
            return;
        }
        unset($stored['keys'][$fingerprint]);
        $this->write($stored);
    }

    /**
     * Note that the recovery file was exported now, with the current key in it.
     */
    public function recordExport(?string $by): void
    {
        $fingerprint = $this->currentFingerprint();
        if ($fingerprint === null) {
            return;
        }
        $this->settings->set(self::EXPORTED_SETTING, (string) json_encode([
            'fingerprint' => $fingerprint,
            'at' => Carbon::now()->toIso8601ZuluString(),
            'by' => $by === null ? null : mb_substr($by, 0, 255),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * The last export, when it held the key that is current now; null when
     * the current key was never exported (none was, or the key was rotated
     * or imported since).
     *
     * @return array{at: string|null, by: string|null}|null
     */
    public function exported(): ?array
    {
        $raw = $this->settings->get(self::EXPORTED_SETTING);
        $export = Payload::object($raw === null || $raw === '' ? null : json_decode($raw, true));
        $fingerprint = $this->currentFingerprint();
        if ($fingerprint === null || ($export['fingerprint'] ?? null) !== $fingerprint) {
            return null;
        }

        return ['at' => Payload::nullableString($export['at'] ?? null), 'by' => Payload::nullableString($export['by'] ?? null)];
    }

    /** Read the stored keys again: another request may have changed them since this one read them. */
    public function reload(): void
    {
        $this->settings->reload();
    }

    public function activatedAt(): ?string
    {
        $at = $this->settings->get(self::ACTIVATED_SETTING);

        return $at === null || $at === '' ? null : $at;
    }

    public function activate(): void
    {
        if ($this->activatedAt() === null) {
            $this->settings->set(self::ACTIVATED_SETTING, Carbon::now()->toIso8601ZuluString());
        }
    }

    /**
     * @param  array{current: string|null, keys: array<string, array{key: string, created_at: string|null}>}  $stored
     */
    private function write(array $stored): void
    {
        $this->settings->set(self::SETTING, (string) json_encode($stored, JSON_THROW_ON_ERROR));
        if ($stored['current'] !== null) {
            $this->settings->set(self::FINGERPRINT_SETTING, $stored['current']);
        }
    }

    /**
     * @return array{current: string|null, keys: array<string, array{key: string, created_at: string|null}>}
     */
    private function stored(): array
    {
        $raw = $this->settings->get(self::SETTING);
        $document = Payload::object($raw === null || $raw === '' ? null : json_decode($raw, true));
        $stored = Payload::object($document['keys'] ?? null);
        $keys = [];
        foreach ($stored as $fingerprint => $entry) {
            // PHP makes an array key of digits only an integer: about one key
            // in 2 000 has such a fingerprint, and it is a fingerprint all the same.
            $fingerprint = (string) $fingerprint;
            $entry = Payload::object($entry);
            $encoded = Payload::string($entry['key'] ?? '');
            if (! BackupKey::isFingerprint($fingerprint) || $encoded === '') {
                continue;
            }
            $keys[$fingerprint] = ['key' => $encoded, 'created_at' => Payload::nullableString($entry['created_at'] ?? null)];
        }
        $current = Payload::nullableString($document['current'] ?? null);

        return ['current' => $current !== null && isset($keys[$current]) ? $current : null, 'keys' => $keys];
    }

    /**
     * @param  array{current: string|null, keys: array<string, array{key: string, created_at: string|null}>}  $stored
     */
    private static function key(array $stored, string $fingerprint): ?BackupKey
    {
        $entry = $stored['keys'][$fingerprint] ?? null;
        if ($entry === null) {
            return null;
        }
        try {
            $key = BackupKey::fromBase64($entry['key']);
        } catch (InvalidArgumentException) {
            return null;
        }

        return hash_equals($key->fingerprint(), $fingerprint) ? $key : null;
    }
}
