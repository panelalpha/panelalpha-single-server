<?php

namespace PanelAlpha\ClientArea\Access;

use Composer\InstalledVersions;
use Illuminate\Support\Facades\Log;
use PanelAlpha\ClientArea\Support\Payload;
use Throwable;

/**
 * The edition this panel boots: which packages run, and so the mode
 * `PanelEdition` answers.
 *
 * 1. The installed packages decide what **can** run: a mode is available when
 *    its packages are in the loaded Composer install ({@see InstalledVersions})
 *    and their directories exist. Multi-server needs `edition-multi` on top of
 *    `edition-pro` and `admin-area-controller`; Community needs `community`,
 *    or is what is left when no paid package is there.
 * 2. `APP_EDITION` selects what **is** booted among them: a mode or an edition
 *    name. Unset, unknown or not installed, the highest installed mode boots
 *    (the latter two log a warning once); it never fails the boot.
 *
 * Each edition package's provider asks {@see self::boots()} first and stays
 * inert when its mode is not the booted one. The answer is read at call time,
 * so a test can switch mode with `config(['app.edition' => ...])`.
 */
final class BootedEdition
{
    /** The config key `APP_EDITION` fills (`config/app.php`). */
    public const string CONFIG = 'app.edition';

    /**
     * The Composer packages each mode boots. A package counts when the install
     * lists it and its directory is still there, so a build that deletes a
     * package's directory, its Composer entry or both never boots it.
     *
     * @var array<string, list<string>>
     */
    public const array PACKAGES = [
        EditionMode::COMMUNITY => ['panelalpha/community'],
        EditionMode::SINGLE_SERVER => ['panelalpha/edition-pro', 'panelalpha/admin-area-controller'],
        EditionMode::MULTI_SERVER => ['panelalpha/edition-pro', 'panelalpha/admin-area-controller', 'panelalpha/edition-multi'],
    ];

    /** The modes from the lowest to the highest. */
    private const array ORDER = [EditionMode::COMMUNITY, EditionMode::SINGLE_SERVER, EditionMode::MULTI_SERVER];

    /** @var list<string>|null */
    private static ?array $installed = null;

    /** @var array<string, true> the fallbacks already logged, by `requested→booted` */
    private static array $warned = [];

    /**
     * The booted mode: an {@see EditionMode} constant.
     */
    public static function mode(): string
    {
        $requested = self::configured();
        [$mode, $warning] = self::select($requested, self::installed());
        if ($warning !== null) {
            self::warn((string) $requested, $mode, $warning);
        }

        return $mode;
    }

    /**
     * Whether the packages of `$mode` boot: `edition-pro` and
     * `admin-area-controller` in single-server and multi-server mode,
     * `edition-multi` only in multi-server mode, `community` only in Community.
     */
    public static function boots(string $mode): bool
    {
        $booted = self::mode();

        return $mode === EditionMode::SINGLE_SERVER
            ? in_array($booted, [EditionMode::SINGLE_SERVER, EditionMode::MULTI_SERVER], true)
            : $booted === $mode;
    }

    /**
     * The modes this install can run, the lowest first; Community when no
     * paid mode is installed.
     *
     * @return list<string>
     */
    public static function installed(): array
    {
        return self::$installed ??= self::detect(self::installPath(...));
    }

    /**
     * The modes the packages at `$installPath` can run, the lowest first: a
     * package counts when its path is known and still holds its
     * `composer.json`; Community when neither the `community` package nor the
     * paid packages count.
     *
     * @param  callable(string): ?string  $installPath  a package's install directory, null when not installed
     * @return list<string>
     */
    public static function detect(callable $installPath): array
    {
        $installed = array_values(array_filter(self::ORDER, static function (string $mode) use ($installPath): bool {
            foreach (self::PACKAGES[$mode] as $package) {
                $path = $installPath($package);
                if ($path === null || ! is_file($path.'/composer.json')) {
                    return false;
                }
            }

            return true;
        }));
        // Neither paid package: the Community panel, whatever else is missing.
        if (! in_array(EditionMode::COMMUNITY, $installed, true) && ! in_array(EditionMode::SINGLE_SERVER, $installed, true)) {
            $installed = [EditionMode::COMMUNITY, ...$installed];
        }

        return $installed;
    }

    /**
     * The mode to boot for an `APP_EDITION` value among the installed modes,
     * and the warning when the value cannot be honoured (null when it can, or
     * when it is unset).
     *
     * @param  list<string>  $installed  the lowest first, never empty
     * @return array{0: string, 1: string|null}
     */
    public static function select(?string $requested, array $installed): array
    {
        $highest = $installed === [] ? EditionMode::COMMUNITY : $installed[array_key_last($installed)];
        $requested = trim((string) $requested);
        if ($requested === '') {
            return [$highest, null];
        }

        $mode = self::requestedMode($requested);
        if ($mode === null) {
            return [$highest, sprintf('APP_EDITION=%s names no edition (community, single-server or multi-server); booting %s.', $requested, $highest)];
        }
        if (! in_array($mode, $installed, true)) {
            return [$highest, sprintf('APP_EDITION=%s needs the %s packages, which are not installed; booting %s.', $requested, $mode, $highest)];
        }

        return [$mode, null];
    }

    /**
     * The mode an `APP_EDITION` value names: a mode itself, or an edition name
     * read by {@see EditionMode::of()}; null for anything else.
     */
    public static function requestedMode(string $value): ?string
    {
        $value = strtolower(trim($value));
        if (in_array($value, self::ORDER, true)) {
            return $value;
        }
        if ($value === 'single' || $value === 'multi' || str_starts_with($value, 'single-server-') || str_starts_with($value, 'multi-server-')) {
            return EditionMode::of($value);
        }

        return null;
    }

    /**
     * Forget the detected packages and the logged warnings (tests).
     */
    public static function flush(): void
    {
        self::$installed = null;
        self::$warned = [];
    }

    /**
     * The directory Composer installed `$package` into in the install this
     * process loaded, or null.
     */
    private static function installPath(string $package): ?string
    {
        try {
            return InstalledVersions::isInstalled($package) ? InstalledVersions::getInstallPath($package) : null;
        } catch (Throwable) {
            return null;
        }
    }

    private static function configured(): ?string
    {
        try {
            /** @var mixed $value */
            $value = config(self::CONFIG);
        } catch (Throwable) {
            return null;
        }

        return Payload::nullableString($value);
    }

    private static function warn(string $requested, string $mode, string $warning): void
    {
        $key = $requested.'→'.$mode;
        if (isset(self::$warned[$key])) {
            return;
        }
        self::$warned[$key] = true;

        try {
            Log::warning($warning);
        } catch (Throwable) {
            // The log is not up yet (a very early boot); the panel boots anyway.
        }
    }
}
