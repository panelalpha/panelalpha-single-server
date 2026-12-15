<?php

namespace PanelAlpha\ClientArea\BackupKey;

use PanelAlpha\ClientArea\Support\Payload;
use RuntimeException;

/**
 * A backup key action the panel refuses, with a stable code and the sentence
 * the administrator reads (`client-area::backup_key.refusals.<code>`). The
 * HTTP layer answers it as a 422 `{message, code, errors}` (409 for
 * {@see KEYS_FULL}, {@see ALREADY_ENABLED} and {@see KEYS_BUSY}, 404 for {@see KEY_NOT_FOUND}).
 */
final class BackupKeyRefusal extends RuntimeException
{
    /** A key exists already: rotate it instead. */
    public const string ALREADY_ENABLED = 'backup_key_already_enabled';

    /** No key was made yet. */
    public const string NOT_ENABLED = 'backup_key_not_enabled';

    /** The panel holds as many keys as an Engine takes; remove an earlier one first. */
    public const string KEYS_FULL = 'backup_keys_full';

    /** The panel holds no key with that fingerprint. */
    public const string KEY_NOT_FOUND = 'backup_key_not_found';

    /** The current key is not removed: backups would be written plain and the sealed ones left unreadable. */
    public const string KEY_IS_CURRENT = 'backup_key_is_current';

    /** An earlier key still protects backups or templates, which could not be restored without it. */
    public const string KEY_IN_USE = 'backup_key_in_use';

    /** What was pasted is no key and no recovery file. */
    public const string KEY_INVALID = 'backup_key_invalid';

    /** The panel cannot open its stored keys (its app key changed): import the recovery file. */
    public const string KEYS_UNREADABLE = 'backup_keys_unreadable';

    /** Another change to the key set is running ({@see BackupKeys}): one change at a time. */
    public const string KEYS_BUSY = 'backup_keys_busy';

    public function __construct(public readonly string $reason, public readonly string $field = 'key')
    {
        parent::__construct(Payload::string(__('client-area::backup_key.refusals.'.$reason)));
    }

    public static function full(): self
    {
        return new self(self::KEYS_FULL);
    }

    public function status(): int
    {
        return match ($this->reason) {
            self::KEYS_FULL, self::ALREADY_ENABLED, self::KEYS_BUSY => 409,
            self::KEY_NOT_FOUND => 404,
            default => 422,
        };
    }
}
