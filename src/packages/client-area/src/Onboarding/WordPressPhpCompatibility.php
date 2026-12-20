<?php

namespace PanelAlpha\ClientArea\Onboarding;

/**
 * The oldest WordPress release that runs on each PHP version, from WordPress's
 * own table (https://make.wordpress.org/core/handbook/references/php-compatibility-and-wordpress-versions/).
 * An older release fails at `wp core install` and leaves a site answering 500
 * (WordPress 4.7 on PHP 8 declares `__autoload()`). A PHP version newer than
 * the table takes its newest row; one older than the table runs every release.
 */
final class WordPressPhpCompatibility
{
    /** @var array<string, string> PHP major.minor => the oldest WordPress that runs on it, newest PHP first */
    private const array OLDEST_WORDPRESS = [
        '8.6' => '7.2',
        '8.5' => '6.9',
        '8.4' => '6.7',
        '8.3' => '6.4',
        '8.2' => '6.1',
        '8.1' => '5.9',
        '8.0' => '5.6',
        '7.4' => '5.3',
        '7.3' => '5.0',
        '7.2' => '4.9',
        '7.1' => '4.7',
    ];

    public static function runsOn(string $wordpress, string $php): bool
    {
        $oldest = self::oldestWordPressFor($php);

        return $oldest === null || version_compare($wordpress, $oldest, '>=');
    }

    public static function oldestWordPressFor(string $php): ?string
    {
        foreach (self::OLDEST_WORDPRESS as $tablePhp => $wordpress) {
            if (version_compare(self::majorMinor($php), $tablePhp, '>=')) {
                return $wordpress;
            }
        }

        return null;
    }

    private static function majorMinor(string $php): string
    {
        return implode('.', array_slice(explode('.', $php), 0, 2));
    }
}
