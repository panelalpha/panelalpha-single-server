<?php

namespace PanelAlpha\ClientArea\Support;

/**
 * Plugin and theme slugs compared as wordpress.org compares them: a slug is
 * lowercase, and the site unpacks it under that name whatever case was asked
 * for, so `Hello-Dolly` is `hello-dolly`.
 */
final class WordPressSlugs
{
    /**
     * WordPress ships Hello Dolly as the single file `hello.php`, which
     * WP-CLI lists as `hello`; on wordpress.org it is `hello-dolly`.
     */
    private const PLUGIN_ALIASES = ['hello' => 'hello-dolly'];

    /**
     * @param  list<string>  $slugs
     */
    public static function listed(string $slug, array $slugs): bool
    {
        return $slugs !== [] && in_array(strtolower($slug), array_map(strtolower(...), $slugs), true);
    }

    /**
     * {@see listed()} for an installed plugin's name as the site lists it.
     *
     * @param  list<string>  $slugs
     */
    public static function pluginListed(string $name, array $slugs): bool
    {
        return self::listed($name, $slugs) || self::listed(self::PLUGIN_ALIASES[strtolower($name)] ?? '', $slugs);
    }
}
