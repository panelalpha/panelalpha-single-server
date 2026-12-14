<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The entrypoint's Laravel caches: it drops the previous start's config,
 * route and event caches before its first artisan call, and builds them again
 * from .env alone once every artisan step has run, before the workers start.
 * A cache that cannot be built is dropped and the panel starts without it.
 * bootstrap/app.php points Laravel at them only while their directory exists.
 *
 * @see src/entrypoint.sh
 * @see src/backend/bootstrap/app.php
 */
final class RuntimeCacheBootstrapTest extends TestCase
{
    private const string RESET_START = '# --- runtime caches reset: start ---';

    private const string RESET_END = '# --- runtime caches reset: end ---';

    private const string BUILD_START = '# --- runtime caches: start ---';

    private const string BUILD_END = '# --- runtime caches: end ---';

    public function test_the_caches_are_dropped_before_the_first_artisan_call_and_built_after_the_last(): void
    {
        $script = $this->entrypoint();
        $reset = (int) strpos($script, self::RESET_START);
        $build = (int) strpos($script, self::BUILD_START);

        $this->assertGreaterThan(0, $reset);
        $this->assertLessThan((int) strpos($script, 'php artisan'), $reset);
        $this->assertGreaterThan((int) strrpos(substr($script, 0, $build), 'php artisan'), $build);
        $this->assertGreaterThan((int) strpos($script, 'admin-area:nginx'), $build);
        $this->assertLessThan((int) strpos($script, 'exec supervisord'), $build);
    }

    public function test_the_reset_removes_the_previous_starts_caches(): void
    {
        $root = $this->root();
        mkdir($root.'/cache');
        file_put_contents($root.'/cache/config.php', '<?php return [];');

        $run = $this->runFragment($this->block(self::RESET_START, self::RESET_END), $root);

        $this->assertSame(0, $run['code']);
        $this->assertDirectoryDoesNotExist($root.'/cache');
    }

    public function test_the_caches_are_built_from_dotenv_alone_and_readable_only_by_the_panel(): void
    {
        $root = $this->root();

        $run = $this->runFragment($this->block(self::BUILD_START, self::BUILD_END), $root, ['PANELALPHA_ENGINE_TOKEN' => 'not-for-the-cache']);

        $this->assertSame(0, $run['code'], $run['output']);
        $this->assertSame(['artisan config:cache --no-interaction', 'artisan route:cache --no-interaction', 'artisan event:cache --no-interaction'], $run['calls']);
        $this->assertStringContainsString('[bootstrap] config, route and event caches built', $run['output']);
        // `env -i`: the container's environment never reaches the cached config.
        $this->assertStringNotContainsString('PANELALPHA_ENGINE_TOKEN', (string) file_get_contents($root.'/environment.log'));
        $this->assertSame('0750', substr(sprintf('%o', fileperms($root.'/cache')), -4));
        $this->assertSame('0640', substr(sprintf('%o', fileperms($root.'/cache/config.php')), -4));
    }

    public function test_a_cache_that_cannot_be_built_is_dropped_and_the_start_goes_on(): void
    {
        $root = $this->root();

        $run = $this->runFragment($this->block(self::BUILD_START, self::BUILD_END), $root, [], fail: 'route:cache');

        $this->assertSame(0, $run['code']);
        $this->assertDirectoryDoesNotExist($root.'/cache');
        $this->assertStringContainsString('caches could not be built - the panel runs without them', $run['output']);
    }

    public function test_laravel_reads_the_caches_only_from_the_runtime_directory(): void
    {
        $bootstrap = (string) file_get_contents(base_path('bootstrap/app.php'));

        $this->assertStringContainsString("\$runtimeCache = dirname(dirname(__DIR__)).'/runtime-cache';", $bootstrap);
        $this->assertStringContainsString("'APP_CONFIG_CACHE' => 'config.php', 'APP_ROUTES_CACHE' => 'routes-v7.php', 'APP_EVENTS_CACHE' => 'events.php'", $bootstrap);
        // The checkout has no runtime directory: the suite runs uncached.
        $this->assertDirectoryDoesNotExist(dirname(base_path()).'/runtime-cache');
        $this->assertFalse($this->app->configurationIsCached());
        $this->assertFalse($this->app->routesAreCached());
    }

    private function entrypoint(): string
    {
        return (string) file_get_contents(base_path('../entrypoint.sh'));
    }

    private function block(string $start, string $end): string
    {
        $this->assertSame(1, preg_match('/'.preg_quote($start, '/').'(.*?)'.preg_quote($end, '/').'/s', $this->entrypoint(), $matches));

        return $matches[1];
    }

    private function root(): string
    {
        $root = sys_get_temp_dir().'/panelalpha-runtime-cache-'.bin2hex(random_bytes(6));
        mkdir($root.'/bin', 0777, true);
        mkdir($root.'/backend');

        return $root;
    }

    /**
     * The fragment run with a stub `php` that records its calls and environment
     * and writes the cache file each command names. `env -i` clears the
     * environment, so the stub carries its paths in its own text.
     *
     * @param  array<string, string>  $environment
     * @return array{code: int, output: string, calls: list<string>}
     */
    private function runFragment(string $fragment, string $root, array $environment = [], string $fail = ''): array
    {
        $stub = <<<SH
#!/bin/bash
printf '%s\\n' "\$*" >> '{$root}/calls.log'
env >> '{$root}/environment.log'
[[ "\$2" == '{$fail}' ]] && exit 1
case "\$2" in
    config:cache) touch '{$root}/cache/config.php' ;;
    route:cache) touch '{$root}/cache/routes-v7.php' ;;
    event:cache) touch '{$root}/cache/events.php' ;;
esac
exit 0
SH;
        file_put_contents($root.'/bin/php', $stub);
        chmod($root.'/bin/php', 0755);
        file_put_contents($root.'/fragment.sh', "#!/bin/bash\nset -e\n".$fragment);

        $inherited = getenv();
        $environment = array_merge(is_array($inherited) ? $inherited : [], $environment, [
            'PATH' => $root.'/bin:'.(getenv('PATH') ?: '/usr/bin:/bin'),
            'PANELALPHA_RUNTIME_CACHE' => $root.'/cache',
            'PANELALPHA_BACKEND_ROOT' => $root.'/backend',
        ]);

        $pipes = [];
        $process = proc_open(['bash', $root.'/fragment.sh'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
        $this->assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]).(string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);

        $logged = is_file($root.'/calls.log') ? (string) file_get_contents($root.'/calls.log') : '';

        return ['code' => $code, 'output' => $output, 'calls' => array_values(array_filter(explode("\n", $logged)))];
    }
}
