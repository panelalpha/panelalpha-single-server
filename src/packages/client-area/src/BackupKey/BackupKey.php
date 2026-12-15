<?php

namespace PanelAlpha\ClientArea\BackupKey;

use InvalidArgumentException;
use SensitiveParameter;

/**
 * A backup key: the 32 random bytes the Engines seal the secret values of
 * their backup and template manifests with. It travels as standard base64 and
 * is named everywhere else by its fingerprint (the first 16 hex characters of
 * its SHA-256), as an Engine names it. The panel makes and keeps the key
 * ({@see BackupKeyVault}); a dump, log line or serialised copy shows only the
 * fingerprint.
 *
 * Engine: core/app/Lib/Backup/ManifestKey/ManifestKey.php:22 (fromBase64), :40 (fingerprint).
 */
final readonly class BackupKey
{
    public const int BYTES = 32;

    public const int ENCODED_LENGTH = 44;

    public const string FINGERPRINT = '/^[0-9a-f]{16}$/D';

    private function __construct(#[SensitiveParameter] private string $bytes) {}

    /** A new key from the system's random source. */
    public static function generate(): self
    {
        do {
            $bytes = random_bytes(self::BYTES);
            // The Engine refuses one byte repeated; 32 random bytes never are, the loop only says so.
        } while (count(array_unique(str_split($bytes))) < 2);

        return new self($bytes);
    }

    /**
     * @throws InvalidArgumentException unless it is the canonical base64 of 32 bytes that are not all the same, as an Engine takes it
     */
    public static function fromBase64(#[SensitiveParameter] string $encoded): self
    {
        $bytes = strlen($encoded) === self::ENCODED_LENGTH ? base64_decode($encoded, true) : false;
        if ($bytes === false || strlen($bytes) !== self::BYTES || ! hash_equals(base64_encode($bytes), $encoded)) {
            throw new InvalidArgumentException('The key must be 32 bytes in standard base64 (44 characters).');
        }
        if (count(array_unique(str_split($bytes))) < 2) {
            throw new InvalidArgumentException('The key must be 32 random bytes, not one byte repeated.');
        }

        return new self($bytes);
    }

    public static function isFingerprint(mixed $value): bool
    {
        return is_string($value) && preg_match(self::FINGERPRINT, $value) === 1;
    }

    public function fingerprint(): string
    {
        return substr(hash('sha256', $this->bytes), 0, 16);
    }

    /** The key as an Engine takes it. Never log it, never answer it but from the guarded export. */
    public function encoded(): string
    {
        return base64_encode($this->bytes);
    }

    /** @return array{fingerprint: string} what a dump shows of it */
    public function __debugInfo(): array
    {
        return ['fingerprint' => $this->fingerprint()];
    }

    /**
     * A key is not serialised (a queued job, a cache entry, a session): it is
     * read from the vault where it is needed.
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new \LogicException('A backup key is not serialised.');
    }
}
