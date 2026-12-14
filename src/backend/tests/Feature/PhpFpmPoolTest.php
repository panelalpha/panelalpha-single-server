<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * PHP_FPM_MAX_CHILDREN sizes php-fpm's default `www` pool, as the old
 * panel's `php-fpm-pool.conf` did (there with a default of 40). Unset, the
 * pool is sized from the container's memory (one worker per 64 MB, 5 to 40).
 * This class runs the entrypoint block against a temp root and asserts the
 * generated pool fragment.
 *
 * @see src/entrypoint.sh (php-fpm pool size block)
 * @see src/backend/scripts/write-php-fpm-pool.sh
 */
final class PhpFpmPoolTest extends TestCase
{
    private const FRAGMENT = '/etc/php/8.4/fpm/pool.d/zz-panelalpha-www.conf';

    /** What the last run of the block wrote to stderr. */
    private string $lastStderr = '';

    /** What the last run of the block wrote to stdout. */
    private string $lastStdout = '';

    public function test_unset_sizes_the_pool_from_the_memory(): void
    {
        $fragment = (string) file_get_contents($this->runEntrypointBlock('', extraEnv: ['PHP_FPM_MEMORY_MB' => '1024']).self::FRAGMENT);
        $this->assertStringContainsString("; sized from 1024 MB (one worker per 64 MB, 5 to 40)\n[www]\npm = dynamic\npm.max_children = 16\npm.start_servers = 2\npm.min_spare_servers = 1\npm.max_spare_servers = 3\n", $fragment);
        $this->assertStringContainsString('max_children 16', $this->lastStdout);

        // Never fewer than the image's own 5, never more than the old panel's 40.
        $this->assertStringContainsString("pm.max_children = 5\n", (string) file_get_contents($this->runEntrypointBlock('', extraEnv: ['PHP_FPM_MEMORY_MB' => '200']).self::FRAGMENT));
        $this->assertStringContainsString("pm.max_children = 40\n", (string) file_get_contents($this->runEntrypointBlock('', extraEnv: ['PHP_FPM_MEMORY_MB' => '65536']).self::FRAGMENT));
    }

    public function test_unset_reads_the_memory_of_this_machine(): void
    {
        $fragment = (string) file_get_contents($this->runEntrypointBlock('').self::FRAGMENT);

        $this->assertMatchesRegularExpression('/; sized from \d+ MB .*\npm = dynamic\npm\.max_children = (\d+)\n/s', $fragment);
        preg_match('/pm\.max_children = (\d+)/', $fragment, $m);
        $this->assertGreaterThanOrEqual(5, (int) $m[1]);
        $this->assertLessThanOrEqual(40, (int) $m[1]);
    }

    public function test_a_limit_sizes_the_www_pool(): void
    {
        $root = $this->runEntrypointBlock('40');

        $this->assertSame(
            "; Generated at container start by backend/scripts/write-php-fpm-pool.sh.\n"
            ."; PHP_FPM_MAX_CHILDREN: the most web requests the www pool serves at once.\n"
            ."; PHP_FPM_MAX_CHILDREN\n"
            ."[www]\n"
            ."pm = dynamic\n"
            ."pm.max_children = 40\n"
            ."pm.start_servers = 2\n"
            ."pm.min_spare_servers = 1\n"
            ."pm.max_spare_servers = 3\n",
            (string) file_get_contents($root.self::FRAGMENT),
        );
        // The fragment sorts after the image's www.conf, so its keys win;
        // the long-call fragments already rely on that order.
        $this->assertLessThan(0, strcmp('www.conf', 'zz-panelalpha-www.conf'));
    }

    public function test_a_small_limit_shrinks_the_spare_servers_so_php_fpm_still_starts(): void
    {
        $fragment = (string) file_get_contents($this->runEntrypointBlock('1').self::FRAGMENT);
        $this->assertStringContainsString("pm.max_children = 1\npm.start_servers = 1\npm.min_spare_servers = 1\npm.max_spare_servers = 1\n", $fragment);

        $fragment = (string) file_get_contents($this->runEntrypointBlock('2').self::FRAGMENT);
        $this->assertStringContainsString("pm.max_children = 2\npm.start_servers = 2\npm.min_spare_servers = 1\npm.max_spare_servers = 2\n", $fragment);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidLimits(): array
    {
        return [
            'zero' => ['0'],
            'negative' => ['-5'],
            'too large' => ['5000'],
            'not a number' => ['forty'],
            'a directive' => ['5; include /etc/passwd'],
            'a fraction' => ['2.5'],
        ];
    }

    #[DataProvider('invalidLimits')]
    public function test_an_invalid_limit_is_ignored_and_the_pool_is_sized_from_the_memory(string $limit): void
    {
        $root = $this->runEntrypointBlock($limit, seedFragment: true, extraEnv: ['PHP_FPM_MEMORY_MB' => '512']);

        $this->assertStringContainsString("pm.max_children = 8\n", (string) file_get_contents($root.self::FRAGMENT));
        $this->assertStringContainsString('ignoring PHP_FPM_MAX_CHILDREN', $this->lastStderr);
    }

    public function test_clearing_the_limit_replaces_an_earlier_fragment(): void
    {
        $fragment = (string) file_get_contents($this->runEntrypointBlock('', seedFragment: true, extraEnv: ['PHP_FPM_MEMORY_MB' => '512']).self::FRAGMENT);

        $this->assertStringContainsString("pm.max_children = 8\n", $fragment);
        $this->assertStringNotContainsString('99', $fragment);
    }

    public function test_the_value_falls_back_to_backend_env(): void
    {
        $env = sys_get_temp_dir().'/panelalpha-fpm-env-'.bin2hex(random_bytes(6));
        file_put_contents($env, "APP_ENV=production\nPHP_FPM_MAX_CHILDREN=12\n");

        $root = $this->runEntrypointBlock('', extraEnv: ['PHP_FPM_POOL_ENV' => $env]);

        $this->assertStringContainsString("pm.max_children = 12\n", (string) file_get_contents($root.self::FRAGMENT));
    }

    /**
     * The pool directory is the running PHP's: the CLI's version, which the
     * image installs with php-fpm, even when it differs from the default.
     */
    public function test_the_fragment_goes_to_the_pool_directory_of_the_running_php(): void
    {
        $bin = sys_get_temp_dir().'/panelalpha-fpm-php-'.bin2hex(random_bytes(6));
        mkdir($bin);
        file_put_contents($bin.'/php', "#!/bin/bash\nprintf '8.3'\n");
        chmod($bin.'/php', 0755);

        $root = $this->runEntrypointBlock('', extraEnv: [
            'PHP_FPM_VERSION' => '',
            'PHP_FPM_MEMORY_MB' => '2048',
            'PATH' => $bin.':'.(getenv('PATH') ?: '/usr/bin:/bin'),
        ]);

        $this->assertStringContainsString("pm.max_children = 32\n", (string) file_get_contents($root.'/etc/php/8.3/fpm/pool.d/zz-panelalpha-www.conf'));
        $this->assertFileDoesNotExist($root.self::FRAGMENT);
    }

    public function test_without_a_php_version_the_pool_keeps_the_image_default_and_the_start_goes_on(): void
    {
        $root = $this->runEntrypointBlock('', extraEnv: ['PHP_FPM_VERSION' => 'unknown']);

        $this->assertDirectoryDoesNotExist($root.'/etc/php');
        $this->assertStringContainsString('php-fpm pool not sized', $this->lastStderr);
    }

    private function entrypointBlock(): string
    {
        $script = (string) file_get_contents(base_path('../entrypoint.sh'));
        $this->assertSame(
            1,
            preg_match('/# --- php-fpm pool size: start ---(.*?)# --- php-fpm pool size: end ---/s', $script, $matches),
            'entrypoint.sh must keep the php-fpm pool markers for this test',
        );

        return $matches[1];
    }

    /**
     * @param  array<string, string>  $extraEnv
     * @return string the temp root
     */
    private function runEntrypointBlock(string $limit, bool $seedFragment = false, array $extraEnv = []): string
    {
        $root = sys_get_temp_dir().'/panelalpha-fpm-'.bin2hex(random_bytes(6));
        mkdir($root, 0777, true);
        if ($seedFragment) {
            mkdir(dirname($root.self::FRAGMENT), 0777, true);
            file_put_contents($root.self::FRAGMENT, "[www]\npm.max_children = 99\n");
        }

        $fragment = $root.'/fragment.sh';
        file_put_contents($fragment, "#!/bin/bash\nset -e\n".$this->entrypointBlock());

        $inherited = getenv();
        $pipes = [];
        $environment = array_merge(is_array($inherited) ? $inherited : [], [
            'PHP_FPM_POOL_ROOT' => $root,
            'PHP_FPM_POOL_SCRIPT' => base_path('scripts/write-php-fpm-pool.sh'),
            'PHP_FPM_POOL_ENV' => $root.'/no-such.env',
            'PHP_FPM_MAX_CHILDREN' => $limit,
            'PHP_FPM_VERSION' => '8.4',
        ], $extraEnv);

        $process = proc_open(['bash', $fragment], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
        $this->assertIsResource($process);

        $stdout = (string) stream_get_contents($pipes[1]);
        $this->lastStderr = (string) stream_get_contents($pipes[2]);
        $this->lastStdout = $stdout;
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), $stdout.$this->lastStderr);

        return $root;
    }
}
