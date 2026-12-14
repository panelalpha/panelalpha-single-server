<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The entrypoint's catalogue syncs (old installer.sh:830-831,
 * entrypoint-panel.sh:40,44): after the migrations, at every start, it runs
 * `notifications:sync`, `integrations:sync` and `admin-groups:sync` when the
 * edition has them (the paid Admin Area), skips them in Free, and starts even
 * when one fails.
 *
 * @see src/entrypoint.sh
 */
final class CatalogueSyncBootstrapTest extends TestCase
{
    private const string START = '# --- catalogue syncs: start ---';

    private const string END = '# --- catalogue syncs: end ---';

    public function test_the_paid_syncs_run_after_the_migrations(): void
    {
        $script = (string) file_get_contents(base_path('../entrypoint.sh'));

        $this->assertGreaterThan(
            (int) strpos($script, 'php artisan migrate --force --no-interaction'),
            (int) strpos($script, self::START),
        );

        $run = $this->runBlock("notifications:sync  Synchronize\nintegrations:sync  Sync\nadmin-groups:sync  Sync\nemail:set-default  Style");

        $this->assertSame(0, $run['code']);
        $this->assertSame(
            ['artisan list --raw --no-interaction', 'artisan notifications:sync --no-interaction', 'artisan integrations:sync --no-interaction', 'artisan admin-groups:sync --no-interaction'],
            $run['calls'],
        );
        $this->assertStringContainsString('[bootstrap] admin-groups:sync OK', $run['output']);
    }

    public function test_free_has_none_of_them_and_runs_nothing(): void
    {
        $run = $this->runBlock("migrate  Run the migrations\nusers:create  Create a user");

        $this->assertSame(0, $run['code']);
        $this->assertSame(['artisan list --raw --no-interaction'], $run['calls']);
    }

    public function test_a_failed_sync_is_logged_and_the_start_goes_on(): void
    {
        $run = $this->runBlock("notifications:sync  Synchronize\nintegrations:sync  Sync", fail: 'integrations:sync');

        $this->assertSame(0, $run['code']);
        $this->assertStringContainsString('[bootstrap] integrations:sync failed', $run['output']);
        $this->assertStringContainsString('[bootstrap] notifications:sync OK', $run['output']);
    }

    /**
     * The block run with a stub `php`: `artisan list --raw` prints $commands.
     *
     * @return array{code: int, output: string, calls: list<string>}
     */
    private function runBlock(string $commands, string $fail = ''): array
    {
        $script = (string) file_get_contents(base_path('../entrypoint.sh'));
        $this->assertSame(1, preg_match('/'.preg_quote(self::START, '/').'(.*?)'.preg_quote(self::END, '/').'/s', $script, $matches));

        $root = sys_get_temp_dir().'/panelalpha-catalogue-'.bin2hex(random_bytes(6));
        mkdir($root.'/bin', 0777, true);
        $calls = $root.'/calls.log';
        file_put_contents($root.'/bin/php', <<<'SH'
#!/bin/bash
printf '%s\n' "$*" >> "$PANELALPHA_TEST_CALLS"
if [[ "$1" == "artisan" && "$2" == "list" ]]; then
    printf '%s\n' "$PANELALPHA_TEST_COMMANDS"
    exit 0
fi
if [[ "$1" == "artisan" && "$2" == "$PANELALPHA_TEST_FAIL" ]]; then
    exit 1
fi
exit 0
SH);
        chmod($root.'/bin/php', 0755);
        file_put_contents($root.'/fragment.sh', "#!/bin/bash\nset -e\n".$matches[1]);

        $inherited = getenv();
        $environment = array_merge(is_array($inherited) ? $inherited : [], [
            'PATH' => $root.'/bin:'.(getenv('PATH') ?: '/usr/bin:/bin'),
            'PANELALPHA_TEST_CALLS' => $calls,
            'PANELALPHA_TEST_COMMANDS' => $commands,
            'PANELALPHA_TEST_FAIL' => $fail,
        ]);

        $pipes = [];
        $process = proc_open(['bash', $root.'/fragment.sh'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
        $this->assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]).(string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);

        $logged = is_file($calls) ? (string) file_get_contents($calls) : '';

        return ['code' => $code, 'output' => $output, 'calls' => array_values(array_filter(explode("\n", $logged)))];
    }
}
