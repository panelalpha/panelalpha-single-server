<?php

namespace PanelAlpha\EngineClient\Support;

/**
 * How the manifest of one of an Engine's own backups was written, as the
 * Engine recorded it on the backup's row when it wrote the manifest: the
 * `encryption` of a row of `GET /projects/{u}/backups`, of one backup, of
 * `GET /backups/kept` and of one kept backup. No store is read for it.
 *
 * The Engine answers three forms, and an Engine before the field none:
 *
 * - `null`: the secret values are plain, or the backup has no manifest
 *   ({@see PLAIN});
 * - `{cipher, key_fingerprint, readable}`: sealed with that backup key, and
 *   whether the Engine holds the key as it answers ({@see SEALED});
 * - `{"recorded": false}`: the manifest was written before the Engine
 *   recorded this, so it may be plain or sealed ({@see UNKNOWN}, never read
 *   as plain);
 * - no `encryption` at all: an Engine that does not say ({@see ofRow()}
 *   answers null).
 *
 * A backup in a store, read by its manifest, is {@see StoredBackup::encryptionOf()}.
 *
 * Engine: core/app/Lib/Backup/ManifestKey/RecordedEncryption.php:29 (of), :14 (NOT_RECORDED),
 * core/app/Http/Resources/BackupResource.php:27, core/app/Http/Resources/KeptBackupResource.php:17.
 */
final readonly class BackupEncryption
{
    /** The manifest's secret values are plain, or the backup has no manifest. */
    public const string PLAIN = 'plain';

    /** The manifest's secret values are sealed with a backup key. */
    public const string SEALED = 'sealed';

    /** The Engine did not record how the manifest was written: plain or sealed, it cannot say. */
    public const string UNKNOWN = 'unknown';

    /**
     * @param  string|null  $keyFingerprint  the backup key's, for a sealed manifest
     * @param  bool|null  $readable  whether the asked Engine holds that key, for a sealed manifest
     */
    private function __construct(
        public string $state,
        public ?string $cipher = null,
        public ?string $keyFingerprint = null,
        public ?bool $readable = null,
    ) {}

    /**
     * @param  array<string, mixed>  $row  one backup as the Engine answered it
     * @return self|null null when the row carries no `encryption`: the Engine does not say
     */
    public static function ofRow(array $row): ?self
    {
        if (! array_key_exists('encryption', $row)) {
            return null;
        }
        if ($row['encryption'] === null) {
            return new self(self::PLAIN);
        }
        $encryption = Payload::object($row['encryption']);
        $fingerprint = Payload::string($encryption['key_fingerprint'] ?? '');
        if ($fingerprint === '') {
            // `{"recorded": false}`, and anything else that names no key: not known, so not plain.
            return new self(self::UNKNOWN);
        }

        return new self(self::SEALED, Payload::nullableString($encryption['cipher'] ?? null), $fingerprint, ($encryption['readable'] ?? false) === true);
    }

    public function isSealed(): bool
    {
        return $this->state === self::SEALED;
    }

    public function isUnknown(): bool
    {
        return $this->state === self::UNKNOWN;
    }

    /** Whether the manifest is sealed with that backup key. */
    public function sealedWith(string $fingerprint): bool
    {
        return $this->keyFingerprint === $fingerprint;
    }

    /**
     * What a panel answer carries for the backup.
     *
     * @return array{state: string, cipher: string|null, key_fingerprint: string|null, readable: bool|null}
     */
    public function toArray(): array
    {
        return ['state' => $this->state, 'cipher' => $this->cipher, 'key_fingerprint' => $this->keyFingerprint, 'readable' => $this->readable];
    }

    /**
     * The same for a row as the Engine answered it; null when the Engine does not say.
     *
     * @param  array<string, mixed>  $row
     * @return array{state: string, cipher: string|null, key_fingerprint: string|null, readable: bool|null}|null
     */
    public static function present(array $row): ?array
    {
        return self::ofRow($row)?->toArray();
    }
}
