<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The entrypoint's "install workers" block: how many WordPress installs run at
 * once (supervisord's `queue-worker-installs`).
 * PANELALPHA_INSTALL_WORKERS when it is 1 to 6, else one per 2 GB of memory,
 * 1 to 3. supervisord refuses to start on a missing `%(ENV_…)s`, so the block
 * always exports a value.
 *
 * @see src/entrypoint.sh
 */
final class InstallWorkersBootstrapTest extends TestCase
{
    /**
     * @return array<string, array{string, string, string}>
     */
    public static function cases(): array
    {
        return [
            'a small container gets one' => ['', '1024', '1'],
            'one per 2 GB' => ['', '4096', '2'],
            'at most three from memory' => ['', '65536', '3'],
            'an operator value wins' => ['5', '1024', '5'],
            'an invalid value is ignored' => ['many', '4096', '2'],
            'zero is ignored' => ['0', '1024', '1'],
        ];
    }

    #[DataProvider('cases')]
    public function test_the_number_of_install_workers(string $configured, string $memoryMb, string $expected): void
    {
        $run = $this->runBlock(['PANELALPHA_INSTALL_WORKERS' => $configured, 'PANELALPHA_MEMORY_MB' => $memoryMb]);

        $this->assertSame(0, $run['code'], $run['output']);
        $this->assertSame($expected, $run['exported']);
        $this->assertStringContainsString("[bootstrap] WordPress install workers: {$expected}", $run['output']);
    }

    public function test_the_block_runs_before_supervisord(): void
    {
        $script = (string) file_get_contents(base_path('../entrypoint.sh'));

        $this->assertLessThan((int) strpos($script, 'exec supervisord'), (int) strpos($script, '# --- install workers: start ---'));
        $this->assertStringContainsString('numprocs=%(ENV_PANELALPHA_INSTALL_WORKERS)s', (string) file_get_contents(base_path('../config/supervisord.conf')));
    }

    /**
     * @param  array<string, string>  $environment
     * @return array{code: int, output: string, exported: string}
     */
    private function runBlock(array $environment): array
    {
        $script = (string) file_get_contents(base_path('../entrypoint.sh'));
        $this->assertSame(1, preg_match('/# --- install workers: start ---(.*?)# --- install workers: end ---/s', $script, $matches));

        $file = sys_get_temp_dir().'/panelalpha-install-workers-'.bin2hex(random_bytes(6)).'.sh';
        file_put_contents($file, "#!/bin/bash\nset -e\n".$matches[1]."\nprintf 'EXPORTED=%s\\n' \"\$(printenv PANELALPHA_INSTALL_WORKERS)\"\n");

        $inherited = getenv();
        $pipes = [];
        $process = proc_open(['bash', $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, array_merge(is_array($inherited) ? $inherited : [], $environment));
        $this->assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]).(string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        unlink($file);

        preg_match('/^EXPORTED=(.*)$/m', $output, $exported);

        return ['code' => $code, 'output' => $output, 'exported' => $exported[1] ?? ''];
    }
}
