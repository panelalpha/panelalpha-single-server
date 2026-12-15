<?php

namespace Tests\Feature\Docs;

use Composer\InstalledVersions;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * A package an edition may leave out (the AI Console, `panelalpha/ai-console`)
 * keeps its own checks, the way the paid editions keep theirs
 * (ProductSplitTest), so an edition without it builds and passes every check
 * with none of its code or config: src/backend names it only in the
 * `require` of the Composer file that installs it.
 *
 * - Its tests are `src/packages/<package>/tests` (namespace
 *   `Tests\<Package>\`, which its `tests/bootstrap.php` maps), run by its own
 *   `phpunit.xml` with src/backend's environment. src/backend's suite runs
 *   them in their own process while the package is installed, and skips them
 *   when it is not.
 * - Its analysis is its own `phpstan.neon` and `psalm.xml`: src/backend's
 *   configs plus the package's root, paths relative to the package
 *   (`php vendor/bin/phpstan analyse -c ../packages/<package>/phpstan.neon`,
 *   `php vendor/bin/psalm -c ../packages/<package>/psalm.xml`, in
 *   src/backend). src/backend's configs never name it
 *   (StaticAnalysisConfigTest pins their roots).
 *
 * A package with its own suite is found by its `phpunit.xml` (PackageSuites).
 */
final class PackageSuitesTest extends TestCase
{
    use PackageSuites;

    public function test_a_package_suite_runs_only_in_its_own_configuration(): void
    {
        $suites = $this->suitesOrSkip();
        $main = (string) file_get_contents(base_path('phpunit.xml'));
        $composer = (string) file_get_contents(base_path('composer.json'));

        foreach ($suites as $name => $path) {
            $suite = (string) file_get_contents($path.'/phpunit.xml');
            $this->assertStringContainsString('bootstrap="tests/bootstrap.php"', $suite, $name);
            $this->assertFileExists($path.'/tests/bootstrap.php');
            $this->assertStringContainsString('<directory>tests</directory>', $suite, $name);
            $this->assertStringContainsString('cacheDirectory="../../backend/.phpunit.cache/'.$name.'"', $suite, $name);
            $this->assertStringContainsString('failOnRisky="true"', $suite, $name);
            $this->assertSame($this->phpBlock($main), $this->phpBlock($suite), "{$name}/phpunit.xml must set src/backend's environment.");

            // src/backend's suite and autoloader name none of it.
            $this->assertStringNotContainsString("../packages/{$name}/", $main);
            $this->assertStringNotContainsString("../packages/{$name}/", $composer);
            $this->assertDirectoryDoesNotExist(base_path('tests/Feature/'.str_replace('-', '', ucwords($name, '-'))));
        }
    }

    /**
     * The package's analysis is src/backend's with the package's root added
     * after the Community ones, so the two cannot drift apart; nothing else.
     */
    public function test_a_package_analysis_is_the_hosts_plus_its_own_root(): void
    {
        $phpstan = (string) file_get_contents(base_path('phpstan.neon'));
        $psalm = (string) file_get_contents(base_path('psalm.xml'));
        $community = "        - ../packages/community/src\n";
        $psalmCommunity = "        <directory name=\"../packages/community/src\"/>\n";
        $this->assertStringContainsString($community, $phpstan);
        $this->assertStringContainsString($psalmCommunity, $psalm);

        foreach ($this->suitesOrSkip() as $name => $path) {
            $this->assertStringNotContainsString("../packages/{$name}/", $phpstan, 'src/backend/phpstan.neon must not analyse '.$name);
            $this->assertStringNotContainsString("../packages/{$name}/", $psalm, 'src/backend/psalm.xml must not analyse '.$name);

            $expected = self::inPackageDirectory(str_replace($community, $community."        - ../packages/{$name}/src\n", $phpstan));
            $this->assertSame(
                $this->withoutLeadingComment($expected),
                $this->withoutLeadingComment((string) file_get_contents($path.'/phpstan.neon')),
                "{$name}/phpstan.neon",
            );

            $expected = self::inPackageDirectory(str_replace(
                $psalmCommunity,
                $psalmCommunity
                    ."        <!-- panelalpha/{$name}: analysed only with this config, on an install that has it. -->\n"
                    ."        <directory name=\"../packages/{$name}/src\"/>\n",
                $psalm,
            ));
            $this->assertSame($expected, (string) file_get_contents($path.'/psalm.xml'), "{$name}/psalm.xml");
        }
    }

    /**
     * src/backend's suppression budget (StaticAnalysisConfigTest) covers the
     * package's source too: none.
     */
    public function test_a_package_source_carries_no_inline_suppression(): void
    {
        $offenders = [];
        foreach ($this->suitesOrSkip() as $name => $path) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path.'/src', \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (preg_match('/@(?:phpstan-ignore|psalm-suppress|psalm-ignore)/', (string) file_get_contents($file->getPathname())) === 1) {
                    $offenders[] = $name.': '.$file->getPathname();
                }
            }
        }

        $this->assertSame([], $offenders, 'Inline suppressions are fixed in code, not added.');
    }

    public function test_an_installed_package_suite_passes_in_its_own_process(): void
    {
        $installed = array_filter(
            $this->suitesOrSkip(),
            static fn (string $path): bool => InstalledVersions::isInstalled(self::composerName($path)),
        );
        if ($installed === []) {
            $this->markTestSkipped('No package with its own suite is installed: the edition installed here leaves them out.');
        }

        foreach ($installed as $name => $path) {
            $process = new Process([
                PHP_BINARY,
                base_path('vendor/bin/phpunit'),
                '-c',
                $path.'/phpunit.xml',
                '--colors=never',
            ], base_path(), null, null, 900);
            $process->run();

            $output = $process->getOutput().$process->getErrorOutput();
            $this->assertSame(0, $process->getExitCode(), "The {$name} suite failed:\n".$output);
            $this->assertMatchesRegularExpression('/^OK\b/m', $output, $name);
            $this->assertStringNotContainsString('Incomplete', $output, $name);
        }
    }

    /**
     * @return array<string, string>
     */
    private function suitesOrSkip(): array
    {
        $suites = self::packageSuites();
        if ($suites === []) {
            $this->markTestSkipped('No package has its own suite.');
        }

        return $suites;
    }

    private static function composerName(string $path): string
    {
        $composer = json_decode((string) file_get_contents($path.'/composer.json'), true);

        return is_array($composer) && is_string($composer['name'] ?? null) ? $composer['name'] : '';
    }

    /**
     * A config written relative to src/backend, rewritten relative to
     * src/packages/<package>: `../packages/x` becomes `../x`, any other path
     * `../../backend/<path>` (ProductSplitTest::inEditionDirectory, one level up).
     */
    private static function inPackageDirectory(string $config): string
    {
        $rebase = static fn (string $path): string => str_starts_with($path, '../packages/')
            ? '../'.substr($path, strlen('../packages/'))
            : '../../backend/'.$path;

        $config = (string) preg_replace_callback('/^(\s+- )(?!PanelAlpha\\\\)(\S+)$/m', static fn (array $m): string => $m[1].$rebase($m[2]), $config);
        $config = (string) preg_replace_callback('/(<(?:directory|file) name=")([^"]+)(")/', static fn (array $m): string => $m[1].$rebase($m[2]).$m[3], $config);

        return (string) preg_replace('/(config )(vendor\/vimeo)/', '$1../../backend/$2', $config);
    }

    /**
     * The neon config without its leading comment block (the package's file
     * explains itself first).
     */
    private function withoutLeadingComment(string $config): string
    {
        $lines = explode("\n", $config);
        while ($lines !== [] && ($lines[0] === '' || str_starts_with($lines[0], '#'))) {
            array_shift($lines);
        }

        return implode("\n", $lines);
    }

    private function phpBlock(string $configuration): string
    {
        $this->assertSame(1, preg_match('#<php>.*?</php>#s', $configuration, $match));

        return $match[0];
    }
}
