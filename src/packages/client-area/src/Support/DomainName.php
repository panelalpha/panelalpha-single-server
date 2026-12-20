<?php

namespace PanelAlpha\ClientArea\Support;

/**
 * A domain name as the panel and the Engine store it: trimmed and lower case,
 * since DNS names compare without case and the Engine keeps them lower case.
 */
final class DomainName
{
    public static function of(string $domain): string
    {
        return strtolower(trim($domain));
    }

    /**
     * The name a project is created on: the Engine drops a leading `www.` of a
     * new project's domain, as the old panel did (`Helper::removeWwwPrefix`).
     */
    public static function withoutWww(string $domain): string
    {
        $name = self::of($domain);

        return str_starts_with($name, 'www.') ? substr($name, 4) : $name;
    }
}
