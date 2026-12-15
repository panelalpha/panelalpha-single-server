<?php

namespace PanelAlpha\EngineClient\Contracts;

use PanelAlpha\EngineClient\EngineClient;

/**
 * Whoever keeps the backup keys of the Engines (the panel): asked for a key
 * an Engine lacks when that Engine refuses a backup or a template sealed with
 * it (409 `backup_key_mismatch`), so the refused call can be sent once more
 * ({@see \PanelAlpha\EngineClient\Support\BackupKeyRetry}).
 *
 * The host binds it; unbound, a refusal is simply the caller's. The client
 * itself keeps no key.
 */
interface BackupKeySupplier
{
    /**
     * Give the Engine the key with that fingerprint, leaving its current key
     * what it should be. True only when the Engine now holds it; never throws
     * for an Engine that refuses or cannot be reached.
     */
    public function supply(EngineClient $engine, string $fingerprint): bool;
}
