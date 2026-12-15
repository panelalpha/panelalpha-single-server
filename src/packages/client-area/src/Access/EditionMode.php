<?php

namespace PanelAlpha\ClientArea\Access;

use PanelAlpha\ClientArea\Contracts\PanelEdition;

/**
 * The mode a {@see PanelEdition} name stands for: Community, a paid
 * single-server panel or a multi-server panel. A name the panel does not know
 * (a future licence-server edition) is read by its prefix, so a
 * `multi-server-*` name is always multi-server.
 */
final class EditionMode
{
    public const string COMMUNITY = 'community';

    public const string SINGLE_SERVER = 'single-server';

    public const string MULTI_SERVER = 'multi-server';

    public static function of(string $edition): string
    {
        if ($edition === PanelEdition::COMMUNITY) {
            return self::COMMUNITY;
        }

        return self::isMultiServer($edition) ? self::MULTI_SERVER : self::SINGLE_SERVER;
    }

    public static function isCommunity(string $edition): bool
    {
        return $edition === PanelEdition::COMMUNITY;
    }

    public static function isMultiServer(string $edition): bool
    {
        return $edition === PanelEdition::MULTI_SERVER || str_starts_with($edition, 'multi-server-');
    }

    /**
     * The name a panel of `$mode` answers when the licence has named no edition
     * of that mode: Community, or the legacy `single` / `multi`.
     */
    public static function unnamed(string $mode): string
    {
        return match ($mode) {
            self::COMMUNITY => PanelEdition::COMMUNITY,
            self::MULTI_SERVER => PanelEdition::MULTI_SERVER,
            default => PanelEdition::SINGLE_SERVER,
        };
    }
}
