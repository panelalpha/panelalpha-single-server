<?php

namespace Tests\Feature\ClientArea;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use PanelAlpha\ClientArea\Access\BootedEdition;
use PanelAlpha\ClientArea\Access\DefaultPanelEdition;
use PanelAlpha\ClientArea\Access\EditionMode;
use PanelAlpha\ClientArea\Contracts\CommunityPanel;
use PanelAlpha\ClientArea\Contracts\PanelEdition;
use PanelAlpha\Community\Setup\SingleUserCommunityPanel;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The edition the panel boots: the installed packages say what can run,
 * `APP_EDITION` (`config('app.edition')`) picks one of them.
 *
 * Contract:
 * - Installed: Community with the `community` package or without any paid
 *   package; single-server with `edition-pro` and `admin-area-controller`;
 *   multi-server with those and `edition-multi`. A package counts only while
 *   Composer lists it and its directory holds its `composer.json`, so a build
 *   that deletes `edition-multi` (its directory, its entry or both) cannot
 *   boot multi-server.
 * - Selected: `community`, `single-server`, `multi-server` (any case), or an
 *   edition name for its mode (`single-server-pro`, `multi-server-business`,
 *   the legacy `single` / `multi`, `single-server-community`). Unset or empty:
 *   the highest installed mode. A mode that is not installed or a value that
 *   names none: the highest installed mode and one logged warning; the boot
 *   never fails.
 * - Booting: `community` boots only in Community, the paid single-server
 *   packages in single-server and multi-server, `edition-multi` only in
 *   multi-server.
 * - The Free install has the Community packages only, so it always boots
 *   Community, whatever `APP_EDITION` says.
 */
final class BootedEditionTest extends TestCase
{
    private const array C = [EditionMode::COMMUNITY];

    private const array S = [EditionMode::SINGLE_SERVER];

    private const array SM = [EditionMode::SINGLE_SERVER, EditionMode::MULTI_SERVER];

    private const array CSM = [EditionMode::COMMUNITY, EditionMode::SINGLE_SERVER, EditionMode::MULTI_SERVER];

    /** @var list<string> */
    private array $temporary = [];

    protected function setUp(): void
    {
        parent::setUp();
        BootedEdition::flush();
    }

    protected function tearDown(): void
    {
        foreach ($this->temporary as $directory) {
            File::deleteDirectory($directory);
        }
        foreach (['APP_EDITION'] as $variable) {
            putenv($variable);
            unset($_ENV[$variable], $_SERVER[$variable]);
        }
        BootedEdition::flush();
        parent::tearDown();
    }

    /**
     * Every installed set (as the Free, Pro and Multi builds and a development
     * tree with every package have them) with every kind of `APP_EDITION`.
     *
     * @return array<string, array{0: list<string>, 1: string|null, 2: string, 3: bool}>
     */
    public static function selections(): array
    {
        $cases = [];
        $installs = ['Free' => self::C, 'Pro' => self::S, 'Multi' => self::SM, 'every package' => self::CSM];
        $values = [
            'unset' => null,
            'empty' => '',
            'community' => 'community',
            'single-server' => 'single-server',
            'multi-server' => 'multi-server',
            'Multi-Server (case, spaces)' => ' Multi-Server ',
            'single-server-pro' => 'single-server-pro',
            'single-server-business' => 'single-server-business',
            'single-server-community' => 'single-server-community',
            'multi-server-business' => 'multi-server-business',
            'legacy single' => 'single',
            'legacy multi' => 'multi',
            'unknown' => 'enterprise',
        ];
        $modeOf = [
            'community' => EditionMode::COMMUNITY,
            'single-server' => EditionMode::SINGLE_SERVER,
            'multi-server' => EditionMode::MULTI_SERVER,
            'Multi-Server (case, spaces)' => EditionMode::MULTI_SERVER,
            'single-server-pro' => EditionMode::SINGLE_SERVER,
            'single-server-business' => EditionMode::SINGLE_SERVER,
            'single-server-community' => EditionMode::COMMUNITY,
            'multi-server-business' => EditionMode::MULTI_SERVER,
            'legacy single' => EditionMode::SINGLE_SERVER,
            'legacy multi' => EditionMode::MULTI_SERVER,
        ];
        foreach ($installs as $install => $installed) {
            $highest = $installed[array_key_last($installed)];
            foreach ($values as $label => $value) {
                $wanted = $modeOf[$label] ?? null;
                if ($value === null || $value === '') {
                    $cases["{$install}, {$label}"] = [$installed, $value, $highest, false];
                } elseif ($wanted !== null && in_array($wanted, $installed, true)) {
                    $cases["{$install}, {$label}"] = [$installed, $value, $wanted, false];
                } else {
                    $cases["{$install}, {$label}"] = [$installed, $value, $highest, true];
                }
            }
        }

        return $cases;
    }

    /**
     * @param  list<string>  $installed
     */
    #[DataProvider('selections')]
    public function test_app_edition_selects_among_the_installed_editions(array $installed, ?string $requested, string $mode, bool $warns): void
    {
        [$selected, $warning] = BootedEdition::select($requested, $installed);

        $this->assertSame($mode, $selected);
        $this->assertSame($warns, $warning !== null, (string) $warning);
        if ($warning !== null) {
            $this->assertStringContainsString('APP_EDITION='.trim((string) $requested), $warning);
            $this->assertStringContainsString('booting '.$mode, $warning);
        }
    }

    public function test_the_installed_packages_decide_what_can_run(): void
    {
        $root = $this->temporaryDirectory();
        foreach (['community', 'edition-pro', 'admin-area-controller', 'edition-multi'] as $package) {
            File::ensureDirectoryExists("{$root}/{$package}");
            File::put("{$root}/{$package}/composer.json", '{}');
        }
        $paths = static fn (array $packages): \Closure => static fn (string $package): ?string => in_array($package, $packages, true) ? $root.'/'.substr($package, strlen('panelalpha/')) : null;

        $this->assertSame(self::C, BootedEdition::detect($paths(['panelalpha/community'])));
        $this->assertSame(self::C, BootedEdition::detect($paths([])));
        $this->assertSame(self::S, BootedEdition::detect($paths(['panelalpha/edition-pro', 'panelalpha/admin-area-controller'])));
        $this->assertSame(self::SM, BootedEdition::detect($paths(['panelalpha/edition-pro', 'panelalpha/admin-area-controller', 'panelalpha/edition-multi'])));
        $this->assertSame(self::CSM, BootedEdition::detect($paths(['panelalpha/community', 'panelalpha/edition-pro', 'panelalpha/admin-area-controller', 'panelalpha/edition-multi'])));
        // edition-multi alone is no edition: it builds on the paid packages.
        $this->assertSame(self::C, BootedEdition::detect($paths(['panelalpha/edition-multi'])));
        // edition-pro without the Admin Area is not the paid panel either.
        $this->assertSame(self::C, BootedEdition::detect($paths(['panelalpha/edition-pro', 'panelalpha/edition-multi'])));

        // The build deletes edition-multi's directory but leaves its Composer
        // entry: the Pro build.
        File::deleteDirectory("{$root}/edition-multi");
        $this->assertSame(self::S, BootedEdition::detect($paths(['panelalpha/edition-pro', 'panelalpha/admin-area-controller', 'panelalpha/edition-multi'])));
    }

    public function test_the_free_install_boots_community_only(): void
    {
        $this->assertSame(self::C, BootedEdition::installed());
        $this->assertSame(EditionMode::COMMUNITY, BootedEdition::mode());
        $this->assertTrue(BootedEdition::boots(EditionMode::COMMUNITY));
        $this->assertFalse(BootedEdition::boots(EditionMode::SINGLE_SERVER));
        $this->assertFalse(BootedEdition::boots(EditionMode::MULTI_SERVER));
    }

    public function test_an_edition_that_is_not_installed_boots_the_highest_with_one_warning(): void
    {
        Log::spy();
        config(['app.edition' => 'single-server']);

        $this->assertSame(EditionMode::COMMUNITY, BootedEdition::mode());
        $this->assertSame(EditionMode::COMMUNITY, BootedEdition::mode());
        $this->assertTrue(BootedEdition::boots(EditionMode::COMMUNITY));

        Log::shouldHaveReceived('warning')
            ->once()
            ->with('APP_EDITION=single-server needs the single-server packages, which are not installed; booting community.');
    }

    public function test_the_free_panel_boots_as_community_under_any_app_edition(): void
    {
        $this->bootWith('multi-server');

        $this->assertSame(EditionMode::COMMUNITY, BootedEdition::mode());
        $this->assertInstanceOf(SingleUserCommunityPanel::class, app(CommunityPanel::class));
        $this->assertInstanceOf(DefaultPanelEdition::class, app(PanelEdition::class));
        $this->assertSame(PanelEdition::COMMUNITY, app(PanelEdition::class)->edition());
        // The community package's routes are there.
        app('router')->getRoutes()->refreshNameLookups();
        $this->assertTrue(app('router')->getRoutes()->hasNamedRoute('community.hub.status'));
    }

    private function bootWith(string $edition): void
    {
        putenv('APP_EDITION='.$edition);
        $_ENV['APP_EDITION'] = $_SERVER['APP_EDITION'] = $edition;
        BootedEdition::flush();
        $this->refreshApplication();
    }

    private function temporaryDirectory(): string
    {
        $directory = sys_get_temp_dir().'/booted-edition-'.bin2hex(random_bytes(6));
        File::ensureDirectoryExists($directory);
        $this->temporary[] = $directory;

        return $directory;
    }
}
