<?php

namespace Tests\Feature\Docs;

/**
 * The packages that keep their own suite: a package an edition may leave out
 * has its tests in `src/packages/<package>/tests`, run by its own
 * `phpunit.xml` (PackageSuitesTest), so src/backend's suite and analysis pass
 * without it. The guards that read the tests (the CA and Engine citations, the
 * Engine contract, the incomplete tests, the test addresses) read these too,
 * while they are checked out. The paid packages are not among them: they run
 * in their edition's suite (`edition/phpunit.xml`, ProductSplitTest).
 */
trait PackageSuites
{
    /**
     * Packages with a `phpunit.xml` that are not such a suite: a standalone
     * library with its own Composer install and CI, which every paid edition
     * requires (`edition-guard`, the paid image's licence check).
     *
     * @var list<string>
     */
    private static array $standaloneLibraries = ['edition-guard'];

    /**
     * @return array<string, string> package directory name => its absolute path
     */
    private static function packageSuites(): array
    {
        $suites = [];
        foreach (glob(dirname(__DIR__, 4).'/packages/*/phpunit.xml') ?: [] as $file) {
            if (in_array(basename(dirname($file)), self::$standaloneLibraries, true)) {
                continue;
            }
            $suites[basename(dirname($file))] = dirname($file);
        }
        ksort($suites);

        return $suites;
    }

    /**
     * The tests directories of the packages with their own suite, keyed by
     * the path a guard names them by (relative to src/backend, like `tests`).
     *
     * @return array<string, string> `../packages/<package>/tests` => its absolute path
     */
    private static function packageTestRoots(): array
    {
        $roots = [];
        foreach (self::packageSuites() as $name => $path) {
            if (is_dir($path.'/tests')) {
                $roots['../packages/'.$name.'/tests'] = $path.'/tests';
            }
        }

        return $roots;
    }
}
