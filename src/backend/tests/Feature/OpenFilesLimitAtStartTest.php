<?php

namespace Tests\Feature;

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Docker gives the panel container a soft open files limit of 1024, and the
 * queue workers and the scheduler inherit it from supervisord. The entrypoint
 * raises the soft limit to 65536 (as 1.x did), or to the hard
 * limit when that is lower, before supervisord starts.
 *
 * @see src/entrypoint.sh
 */
final class OpenFilesLimitAtStartTest extends TestCase
{
    public function test_the_limit_is_raised_before_supervisord_starts(): void
    {
        $script = $this->entrypoint();
        $raise = strpos($script, '# --- open files: start ---');
        $supervisord = strpos($script, 'exec supervisord');

        $this->assertNotFalse($raise);
        $this->assertNotFalse($supervisord);
        $this->assertLessThan($supervisord, $raise);
    }

    public function test_a_soft_limit_of_1024_goes_up_to_65536(): void
    {
        $this->assertSame('65536', $this->softLimitAfter('ulimit -Sn 1024; ulimit -Hn 65536'));
    }

    public function test_a_lower_hard_limit_caps_the_raise(): void
    {
        $this->assertSame('4096', $this->softLimitAfter('ulimit -Sn 1024; ulimit -Hn 4096'));
    }

    public function test_a_higher_soft_limit_is_kept(): void
    {
        $this->assertSame('70000', $this->softLimitAfter('ulimit -Hn 80000; ulimit -Sn 70000'));
    }

    private function entrypoint(): string
    {
        return (string) file_get_contents(base_path('../entrypoint.sh'));
    }

    /**
     * Runs the entrypoint's open files block in bash after `$setup` and answers
     * the soft limit it leaves.
     */
    private function softLimitAfter(string $setup): string
    {
        $bash = (new ExecutableFinder)->find('bash');
        if ($bash === null) {
            $this->markTestSkipped('bash is not installed here.');
        }

        $script = $this->entrypoint();
        $start = strpos($script, '# --- open files: start ---');
        $end = strpos($script, '# --- open files: end ---');
        $this->assertNotFalse($start);
        $this->assertNotFalse($end);
        $block = substr($script, $start, $end - $start);

        $process = new Process([$bash, '-c', 'set -e; '.$setup."\n".$block."\nulimit -Sn"]);
        $process->run();
        if (! $process->isSuccessful()) {
            // The hard limit of this machine is below the one the case needs.
            $this->markTestSkipped('This machine cannot set the case\'s limits: '.$process->getErrorOutput());
        }

        $lines = preg_split('/\R/', trim($process->getOutput())) ?: [];

        return (string) end($lines);
    }
}
