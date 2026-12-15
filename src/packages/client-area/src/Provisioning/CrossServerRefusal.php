<?php

namespace PanelAlpha\ClientArea\Provisioning;

use RuntimeException;

/**
 * Why a backup one Engine wrote cannot be read on another
 * ({@see \PanelAlpha\ClientArea\Contracts\CrossServerBackups::readerOn()}).
 * It carries the reason only; {@see \PanelAlpha\ClientArea\Projects\StoredBackupFailure}
 * words it.
 */
final class CrossServerRefusal extends RuntimeException
{
    /** The backup is on the server's own disk, or in a store the panel does not manage: no other server reaches it. */
    public const string LOCAL_STORE = 'local_store';

    /** The target server's Engine does not read backups from a store by their manifests yet. */
    public const string ENGINE_OUTDATED = 'engine_outdated';

    /** The target server could not attach or read the store (`$detail`: the Engine's or the storage's own words). */
    public const string STORE_UNREACHABLE = 'store_unreachable';

    public function __construct(public readonly string $reason, public readonly ?string $detail = null)
    {
        parent::__construct($detail ?? $reason);
    }
}
