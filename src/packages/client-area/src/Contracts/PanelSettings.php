<?php

namespace PanelAlpha\ClientArea\Contracts;

/**
 * The panel's named settings (the host's `settings` table). Package code never
 * imports `App\…`, so the host binds this.
 */
interface PanelSettings
{
    /**
     * The stored value, or $default when the setting is unset.
     */
    public function get(string $name, ?string $default = null): ?string;

    /**
     * Store a value; the next `get()` in the same request sees it.
     */
    public function set(string $name, string $value): void;

    /**
     * Delete the settings; the next `get()` in the same request sees them gone.
     */
    public function forget(string ...$names): void;

    /**
     * Drop what this request has read, so the next `get()` sees what another
     * request or worker stored since.
     */
    public function reload(): void;

    /**
     * Keep these settings encrypted at rest with the app key: `set()` seals
     * them and `get()` opens them. A package names its secrets once, at boot.
     */
    public function encryptAtRest(string ...$names): void;
}
