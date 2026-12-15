<?php

namespace PanelAlpha\AiConsole\Support;

use Illuminate\Contracts\Container\Container;
use PanelAlpha\ClientArea\Access\SingleUserMode;
use PanelAlpha\ClientArea\Contracts\PanelSettings;
use Throwable;

/**
 * Whether the panel offers the AI Console: the panel setting
 * `ai-console-enabled` (the Admin Area's switch on a multi-user panel), else,
 * on a single-user panel, `ai-console.enabled` (`AI_CONSOLE_ENABLED`, on by
 * default). A multi-user panel's console stays off until its administrator
 * turns it on: every client's messages go to the provider on the panel's own
 * key. Off, the Client Area hides the console and its turns are refused.
 * Neither applies while the release does not offer the console
 * ({@see available()}).
 */
final class ConsoleSwitch
{
    public const string SETTING = 'ai-console-enabled';

    public function __construct(private readonly PanelSettings $settings, private readonly Container $container) {}

    /** `ai-console.available` (`AI_CONSOLE_AVAILABLE`): whether this release offers the console at all. */
    public static function available(): bool
    {
        return config('ai-console.available') === true;
    }

    public function enabled(): bool
    {
        if (! self::available()) {
            return false;
        }
        try {
            $stored = $this->settings->get(self::SETTING);
        } catch (Throwable) {
            // No settings table yet (a fresh install migrating): the config applies.
            $stored = null;
        }
        $stored = $stored === null ? null : filter_var(trim($stored), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        return $stored ?? (SingleUserMode::active($this->container) && Settings::bool('enabled', true));
    }

    public function set(bool $enabled): void
    {
        $this->settings->set(self::SETTING, $enabled ? 'true' : 'false');
    }
}
