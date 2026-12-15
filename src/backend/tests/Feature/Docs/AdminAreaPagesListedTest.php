<?php

namespace Tests\Feature\Docs;

use Tests\TestCase;

/**
 * The Client Area answers an Admin Area address opened on it: on a paid panel
 * it leads to My Projects, on the Community panel to My Projects with the
 * Upgrade popup. It knows those addresses from one list
 * (`client-area/src/app/router/paid-pages.ts`), and the Admin Area adds pages
 * in another repository. So every top-level path of the Admin Area's router
 * must be in one of that file's lists, or a new Admin Area page would show
 * Community users a bare "Page Not Found".
 *
 * Both frontends are submodules; a checkout without them, or with a Client
 * Area from before the list, skips.
 */
final class AdminAreaPagesListedTest extends TestCase
{
    /** The lists of `paid-pages.ts` an Admin Area path may be in. */
    private const LISTS = ['ADMIN_AREA_PAGE_PATHS', 'ADMIN_AREA_PATHS_ANSWERED_HERE', 'PAID_CLIENT_AREA_PATHS'];

    /** Routes only a development build of the Admin Area registers: no panel serves them. */
    private const DEVELOPMENT_ONLY = ['/kitchen-sink'];

    public function test_every_admin_area_page_is_in_the_client_areas_list(): void
    {
        $frontend = dirname(base_path()).'/frontend';
        $routes = $frontend.'/admin-area/src/Routes.js';
        $lists = $frontend.'/client-area/src/app/router/paid-pages.ts';
        if (! is_file($routes) || ! is_file($lists)) {
            $this->markTestSkipped('The Admin Area router or the Client Area list is not checked out.');
        }

        $listed = [];
        foreach (self::LISTS as $name) {
            $listed = [...$listed, ...self::listOf((string) file_get_contents($lists), $name)];
        }
        $paths = self::adminAreaPaths((string) file_get_contents($routes), $frontend.'/admin-area/src');

        $this->assertNotEmpty($paths);
        $this->assertContains('/users', $paths);
        $this->assertSame(
            [],
            array_values(array_diff($paths, $listed, self::DEVELOPMENT_ONLY)),
            'Add these Admin Area paths to a list of client-area/src/app/router/paid-pages.ts:',
        );
    }

    public function test_it_reads_the_first_segment_of_every_absolute_route_path(): void
    {
        $source = <<<'JS'
            const routes = [
              { path: "/login", component: Login },
              // { path: '/packages/create' },
              { path: "/", children: [
                { path: "/dns-servers/:id/import" },
                { path: '/users' },
                { path: ":step?" },
                { path: LICENCE_PATH },
              ] },
              { path: "*" },
            ];
            JS;
        $dir = sys_get_temp_dir().'/aa-routes-'.getmypid();
        @mkdir($dir.'/utils', 0700, true);
        file_put_contents($dir.'/utils/licence.js', 'const LICENCE_PATH = "/licence";');

        try {
            $this->assertSame(['/dns-servers', '/licence', '/login', '/users'], self::adminAreaPaths($source, $dir));
        } finally {
            @unlink($dir.'/utils/licence.js');
            @rmdir($dir.'/utils');
            @rmdir($dir);
        }
    }

    public function test_it_reads_one_named_list_of_the_typescript_file(): void
    {
        $source = <<<'TS'
            export const ADMIN_AREA_PAGE_PATHS = [
              '/admins',
              '/users',
            ] as const
            export const PAID_CLIENT_AREA_PATHS = [
              '/developer',
            ] as const
            TS;

        $this->assertSame(['/admins', '/users'], self::listOf($source, 'ADMIN_AREA_PAGE_PATHS'));
        $this->assertSame(['/developer'], self::listOf($source, 'PAID_CLIENT_AREA_PATHS'));
        $this->assertSame([], self::listOf($source, 'MISSING'));
    }

    /**
     * The first segment of every absolute `path:` of the router outside line
     * comments, a path given as a constant (`path: NAME` or `path: NAME.path`)
     * read from where the Admin Area defines it.
     *
     * @return list<string>
     */
    private static function adminAreaPaths(string $source, string $sourceRoot): array
    {
        // A commented-out route is no route.
        $source = (string) preg_replace('#^\s*//.*$#m', '', $source);
        preg_match_all('/\bpath:\s*(?:([\'"])(\/[^\'"]*)\1|([A-Z][A-Z0-9_]*)(?:\.path)?\b)/', $source, $matches, PREG_SET_ORDER);

        $paths = [];
        foreach ($matches as $match) {
            $path = ($match[3] ?? '') !== '' ? self::constant($match[3], $sourceRoot) : $match[2];
            $segment = explode('/', $path)[1] ?? '';
            if ($segment !== '' && $segment !== '*') {
                $paths['/'.$segment] = true;
            }
        }
        $paths = array_keys($paths);
        sort($paths);

        return $paths;
    }

    /**
     * The path of `const NAME = "/…"` or of a route object `const NAME = { path: "/…" }`
     * (`utils/hubConnection.js` HUB_SETTINGS_ROUTE) in the Admin Area's sources.
     */
    private static function constant(string $name, string $sourceRoot): string
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($sourceRoot, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && $file->getExtension() === 'js'
                && preg_match('/\bconst\s+'.$name.'\s*=\s*(?:\{\s*path:\s*)?([\'"])(\/[^\'"]*)\1/', (string) file_get_contents($file->getPathname()), $match)) {
                return $match[2];
            }
        }
        self::fail("The Admin Area's router uses the path constant {$name}, which no file under {$sourceRoot} defines.");
    }

    /**
     * The quoted entries of `export const NAME = [ … ]`.
     *
     * @return list<string>
     */
    private static function listOf(string $source, string $name): array
    {
        if (! preg_match('/export const '.$name.'\b[^=]*=\s*\[(.*?)\]/s', $source, $block)) {
            return [];
        }
        preg_match_all('/([\'"])(\/[^\'"]*)\1/', $block[1], $entries);

        return $entries[2];
    }
}
