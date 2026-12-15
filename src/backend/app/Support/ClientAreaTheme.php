<?php

namespace App\Support;

use App\Models\Setting;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * The Client Area theme `/home` sends (old `BrandingSetting`): the default, or
 * the branding the paid Admin Area saves as the `userapp.branding` setting,
 * and the user's dark mode on top of either.
 */
final class ClientAreaTheme
{
    /** The theme without a saved branding (old `BrandingSetting::getDefaultTheme()`). */
    public const DEFAULT = [
        'colors' => [
            'base' => '#07C07E',
            'lighten1' => '#1FD895',
            'lighten2' => '#CDF2E5',
            'lighten4' => '#E6F9F2',
            'darken1' => '#0AAA71',
        ],
        'style' => [
            'disableShadows' => false,
            'darkMode' => false,
            'darkUserChangeMode' => true,
        ],
        'logo' => false,
        'darkLogo' => false,
        'favicon' => false,
    ];

    /**
     * The saved branding (the wizard's branding step, the StyleManager after
     * "login as user") without its PNG logo copy, else the default. Community
     * never writes the setting, so it always gets the default.
     *
     * @return array<string, mixed>
     */
    public static function saved(): array
    {
        $theme = Payload::object(json_decode(Setting::get('userapp.branding') ?? '', true));
        if ($theme === []) {
            return self::DEFAULT;
        }
        unset($theme['logo_png']);

        return $theme;
    }

    /**
     * The dark mode of the theme in an `app` block.
     *
     * @param  array<string, mixed>  $app
     */
    public static function darkMode(array $app): bool
    {
        $theme = Payload::object($app['theme'] ?? null);

        return (bool) (Payload::object($theme['style'] ?? null)['darkMode'] ?? false);
    }

    /**
     * An `app` block whose theme has the given dark mode.
     *
     * @param  array<string, mixed>  $app
     * @return array<string, mixed>
     */
    public static function withDarkMode(array $app, mixed $darkMode): array
    {
        $theme = Payload::object($app['theme'] ?? null);
        $style = Payload::object($theme['style'] ?? null);
        $style['darkMode'] = Payload::bool($darkMode) ?? false;
        $theme['style'] = $style;
        $app['theme'] = $theme;

        return $app;
    }
}
