<?php

namespace PanelAlpha\ClientArea\Settings;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use PanelAlpha\ClientArea\Contracts\PanelSettings;

/**
 * The panel's own install id: the `app_id` setting (a UUID v4) the host's
 * migration `…_generate_panel_app_id` makes at the install, in every edition.
 * PanelAlpha Hub knows the panel by it when the owner upgrades and when it
 * picks the panel's GO! plan from the licence server (hub-connect-contract.md
 * §2, §6, §11). Shared by Community and the paid Admin Area, so both read and
 * make the one id the same way.
 */
final class PanelAppId
{
    public const string SETTING = 'app_id';

    private const string LOCK = 'panel:app-id';

    public function __construct(
        private readonly PanelSettings $settings,
    ) {}

    /**
     * The stored id, without surrounding white space; one is made and kept
     * when the row is missing (a settings table restored from before the
     * migration), so two requests never send two different ids.
     *
     * A row written with a trailing newline (`settings:set app_id
     * --from-file`, a pasted id) is the same install id: the licence server
     * and edition-guard's `PanelIdentity` trim it, and an untrimmed id would
     * not match their licence answers. The row is rewritten trimmed.
     */
    public function get(): string
    {
        $stored = (string) $this->settings->get(self::SETTING, '');
        $id = trim($stored);
        if ($id !== '') {
            if ($id !== $stored) {
                $this->settings->set(self::SETTING, $id);
            }

            return $id;
        }

        Cache::lock(self::LOCK, 10)->block(5, function (): void {
            if (trim((string) $this->settings->get(self::SETTING, '')) === '') {
                $this->settings->set(self::SETTING, (string) Str::uuid());
            }
        });

        return trim((string) $this->settings->get(self::SETTING, ''));
    }
}
