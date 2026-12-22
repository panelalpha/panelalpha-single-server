<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use PanelAlpha\ClientArea\Jobs\Application\RefreshProjectBackupsJob;
use PanelAlpha\ClientArea\Jobs\Application\RefreshProjectSourceJob;
use PanelAlpha\ClientArea\Jobs\Application\RefreshProjectWordPressJob;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputDefinition;
use PanelAlpha\ClientArea\Jobs\WordPress\InstallWordPressJob;
use PanelAlpha\ClientArea\Jobs\WordPress\RunWordPressActionJob;
use Tests\TestCase;

/**
 * Parse the supervisord ini
 * **per section**, bind every `artisan` command line against the real Artisan
 * command's input definition (so an unknown option or argument fails here, not
 * in the container where supervisord would mark the program FATAL), and assert
 * the worker table (queues, connections, timeouts, stopwaitsecs, `user=www-data`)
 * with the matching `retry_after`.
 *
 * The connection is the positional argument of `queue:work`; `--connection` is
 * not a Laravel option and would make both workers exit at container start.
 *
 * @see src/config/supervisord.conf
 */
class SupervisorConfigTest extends TestCase
{
    /**
     * @return array<string, array<string, string>>
     */
    private static function parsedSections(): array
    {
        // Not base_path(): the data provider runs before the app is booted.
        $contents = (string) file_get_contents(dirname(__DIR__, 3).'/config/supervisord.conf');

        $sections = [];
        $current = null;
        foreach (preg_split('/\r?\n/', $contents) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, ';')) {
                continue;
            }
            if (preg_match('/^\[(.+)\]$/', $line, $m) === 1) {
                $current = $m[1];
                $sections[$current] = [];
                continue;
            }
            if ($current !== null && str_contains($line, '=')) {
                [$key, $value] = explode('=', $line, 2);
                $sections[$current][trim($key)] = trim($value);
            }
        }

        return $sections;
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function sections(): array
    {
        return self::parsedSections();
    }

    /**
     * Every supervisord program that runs an `artisan` command, one case each so
     * a binding failure is not hidden behind the first program.
     *
     * @return array<string, array{string}>
     */
    public static function artisanProgramProvider(): array
    {
        $programs = [];
        foreach (self::parsedSections() as $section => $values) {
            if (str_starts_with($section, 'program:') && str_contains($values['command'] ?? '', 'artisan')) {
                $programs[$section] = [$section];
            }
        }

        return $programs;
    }

    /**
     * Parse a supervisord `command` into the Artisan command name and its argv,
     * then bind the argv against the command's real input definition plus the
     * application definition (the same `ArgvInput` bind `Command::run()` does).
     * An unknown option/argument throws here.
     *
     * @return array{string, list<string>, ArgvInput}
     */
    private function artisanInvocation(string $section): array
    {
        $command = $this->sections()[$section]['command'];
        $tokens = preg_split('/\s+/', trim($command)) ?: [];

        $artisan = null;
        foreach ($tokens as $index => $token) {
            if (str_ends_with($token, 'artisan')) {
                $artisan = $index;
                break;
            }
        }
        $this->assertNotNull($artisan, "{$section} does not run artisan.");

        /** @var list<string> $argv */
        $argv = array_values(array_slice($tokens, $artisan + 1));
        $name = $argv[0] ?? '';
        $this->assertNotSame('', $name, "{$section} has an empty artisan command.");

        $commands = Artisan::all();
        $this->assertArrayHasKey($name, $commands, "Artisan has no {$name} command.");
        $command = $commands[$name];
        $command->mergeApplicationDefinition();
        $definition = $command->getDefinition();
        $this->assertInstanceOf(InputDefinition::class, $definition);

        // ArgvInput strips the first element (the script name), so prepend one.
        $input = new ArgvInput(['artisan', ...$argv]);
        $input->bind($definition);
        $input->validate();

        return [$name, $argv, $input];
    }

    #[DataProvider('artisanProgramProvider')]
    public function test_every_artisan_program_binds_against_the_real_command_definition(string $section): void
    {
        [$name, $argv, $input] = $this->artisanInvocation($section);

        $this->assertSame($argv[0], $name);
        $this->assertSame($name, $input->getArgument('command'));
    }

    public function test_the_fast_worker_uses_the_database_connection(): void
    {
        $worker = $this->sections()['program:queue-worker'];
        [$name, , $input] = $this->artisanInvocation('program:queue-worker');

        $this->assertSame('queue:work', $name);
        $this->assertSame('www-data', $worker['user']);
        $this->assertSame('database', $input->getArgument('connection'));
        // Only the quick jobs: Engine polling, syncs, refreshes and broadcasts have workers of their own.
        $this->assertSame('default', $input->getOption('queue'));
        $this->assertSame(1, (int) $input->getOption('sleep'));
        $this->assertSame(1, (int) $input->getOption('tries'));
        $this->assertSame(120, (int) $input->getOption('timeout'));
        $this->assertSame(3600, (int) $input->getOption('max-time'));
        $this->assertSame('130', $worker['stopwaitsecs']);
    }

    /**
     * The page refreshes are the sync worker's last queue, so they never wait
     * for or hold up the `default` worker (a plan's limits, for one).
     */
    public function test_the_project_page_refreshes_wait_behind_the_quick_jobs(): void
    {
        [, , $input] = $this->artisanInvocation('program:queue-worker-sync');
        $queues = explode(',', (string) $input->getOption('queue'));

        foreach ([new RefreshProjectWordPressJob(1), new RefreshProjectSourceJob(1), new RefreshProjectBackupsJob(1)] as $job) {
            $this->assertSame($queues[count($queues) - 1], $job->queue, $job::class);
        }
        $this->assertNotContains('refresh', explode(',', (string) $this->artisanInvocation('program:queue-worker')[2]->getOption('queue')));
    }

    /**
     * Each group has a worker of its own on the fast connection, so a deploy
     * burst never starves the `sync` and `refresh` jobs.
     *
     * @return array<string, array{string, string}>
     */
    public static function fastWorkerProvider(): array
    {
        return [
            'default' => ['program:queue-worker', 'default'],
            'mail' => ['program:queue-worker-mail', 'mail'],
            'Engine task polling' => ['program:queue-worker-engine', 'engine-tasks'],
            'sync, then refresh' => ['program:queue-worker-sync', 'sync,refresh'],
            'broadcasts' => ['program:queue-worker-broadcasts', 'broadcasts'],
        ];
    }

    #[DataProvider('fastWorkerProvider')]
    public function test_each_fast_queue_group_has_a_worker_of_its_own(string $section, string $queues): void
    {
        $this->assertArrayHasKey($section, $this->sections());
        $worker = $this->sections()[$section];
        [$name, , $input] = $this->artisanInvocation($section);

        $this->assertSame('queue:work', $name);
        $this->assertSame('www-data', $worker['user']);
        $this->assertSame('database', $input->getArgument('connection'));
        $this->assertSame($queues, $input->getOption('queue'));
        $this->assertSame(120, (int) $input->getOption('timeout'));
        $this->assertSame(3600, (int) $input->getOption('max-time'));
        $this->assertSame('130', $worker['stopwaitsecs']);
        $this->assertSame('true', $worker['stopasgroup'] ?? null);
    }

    public function test_no_two_workers_read_the_same_queue(): void
    {
        $seen = [];
        foreach ($this->sections() as $section => $values) {
            if (! str_contains($values['command'] ?? '', 'queue:work')) {
                continue;
            }
            [, , $input] = $this->artisanInvocation($section);
            foreach (explode(',', (string) $input->getOption('queue')) as $queue) {
                $this->assertArrayNotHasKey($queue, $seen, "{$section} reads {$queue}, which ".($seen[$queue] ?? '')." reads too.");
                $seen[$queue] = $section;
            }
        }

        foreach (['default', 'mail', 'engine-tasks', 'sync', 'refresh', 'broadcasts'] as $queue) {
            $this->assertArrayHasKey($queue, $seen, "No worker reads {$queue}.");
        }
    }

    /**
     * The workers start before Reverb after a container restart, so the
     * broadcast worker retries with a backoff (and waits for Reverb,
     * BroadcastQueueTest); every other worker keeps one try.
     */
    public function test_a_broadcast_that_could_not_be_sent_is_tried_again(): void
    {
        [, , $input] = $this->artisanInvocation('program:queue-worker-broadcasts');

        $this->assertGreaterThanOrEqual(3, (int) $input->getOption('tries'));
        $backoff = array_map('intval', explode(',', (string) $input->getOption('backoff')));
        $this->assertGreaterThan(0, min($backoff));
        $this->assertGreaterThanOrEqual(30, array_sum($backoff), 'The retries outlast a Reverb start.');

        foreach (['program:queue-worker', 'program:queue-worker-mail', 'program:queue-worker-engine', 'program:queue-worker-sync'] as $section) {
            $this->assertSame(1, (int) $this->artisanInvocation($section)[2]->getOption('tries'), $section);
        }
    }

    public function test_the_long_worker_uses_the_long_connection(): void
    {
        $worker = $this->sections()['program:queue-worker-long'];
        [$name, , $input] = $this->artisanInvocation('program:queue-worker-long');

        $this->assertSame('queue:work', $name);
        $this->assertSame('www-data', $worker['user']);
        $this->assertSame('database-long', $input->getArgument('connection'));
        // Installs and the other `long` jobs first, screenshots only when none waits.
        $this->assertSame('long,screenshots', $input->getOption('queue'));
        $this->assertSame(1, (int) $input->getOption('sleep'));
        $this->assertSame(1, (int) $input->getOption('tries'));
        $this->assertSame(1800, (int) $input->getOption('timeout'));
        $this->assertSame(3600, (int) $input->getOption('max-time'));
        $this->assertSame('1810', $worker['stopwaitsecs']);
    }

    /**
     * Installs have workers of their own, as many as the entrypoint sizes
     * (`PANELALPHA_INSTALL_WORKERS`), with the long worker's limits, so a batch
     * of installs does not queue behind one worker.
     */
    public function test_installs_run_on_several_workers_with_the_long_limits(): void
    {
        $worker = $this->sections()['program:queue-worker-installs'];
        [$name, , $input] = $this->artisanInvocation('program:queue-worker-installs');

        $this->assertSame('queue:work', $name);
        $this->assertSame('www-data', $worker['user']);
        $this->assertSame('database-long', $input->getArgument('connection'));
        $this->assertSame(InstallWordPressJob::INSTALLS_QUEUE.','.RunWordPressActionJob::QUEUE, $input->getOption('queue'));
        $this->assertSame(InstallWordPressJob::CONNECTION, $input->getArgument('connection'));
        $this->assertSame(1, (int) $input->getOption('tries'));
        $this->assertSame(1800, (int) $input->getOption('timeout'));
        $this->assertSame('1810', $worker['stopwaitsecs']);
        $this->assertSame('%(ENV_PANELALPHA_INSTALL_WORKERS)s', $worker['numprocs']);
        $this->assertSame('%(program_name)s_%(process_num)02d', $worker['process_name']);
        $this->assertStringNotContainsString('installs', (string) $this->artisanInvocation('program:queue-worker-long')[2]->getOption('queue'));
    }

    public function test_the_background_worker_uses_the_background_connection(): void
    {
        $worker = $this->sections()['program:queue-worker-background'];
        [$name, , $input] = $this->artisanInvocation('program:queue-worker-background');

        $this->assertSame('queue:work', $name);
        $this->assertSame('www-data', $worker['user']);
        $this->assertSame('database-background', $input->getArgument('connection'));
        $this->assertSame('background', $input->getOption('queue'));
        $this->assertSame(1, (int) $input->getOption('sleep'));
        $this->assertSame(1, (int) $input->getOption('tries'));
        $this->assertSame(3600, (int) $input->getOption('timeout'));
        $this->assertSame(3600, (int) $input->getOption('max-time'));
        $this->assertSame('3610', $worker['stopwaitsecs']);
    }

    public function test_the_scheduler_and_reverb_run_without_interaction(): void
    {
        [$scheduler, , $schedulerInput] = $this->artisanInvocation('program:scheduler');
        [$reverb, , $reverbInput] = $this->artisanInvocation('program:reverb');

        $this->assertSame('schedule:work', $scheduler);
        $this->assertTrue($schedulerInput->getOption('no-interaction'));
        $this->assertSame('www-data', $this->sections()['program:scheduler']['user']);

        $this->assertSame('reverb:start', $reverb);
        $this->assertTrue($reverbInput->getOption('no-interaction'));
        $this->assertSame('www-data', $this->sections()['program:reverb']['user']);
    }

    public function test_a_scheduler_stop_reaches_the_run_holding_a_task_lock(): void
    {
        // SIGTERM to `schedule:work` alone would leave its `schedule:run` to be killed later with the
        // `withoutOverlapping()` lock held. Signalled as a group, the run releases the lock (Laravel's
        // releaseOnTerminationSignals), and supervisord kills what is left before Docker's 10 s stop timeout.
        $scheduler = $this->sections()['program:scheduler'];

        $this->assertSame('true', $scheduler['stopasgroup'] ?? null);
        $this->assertSame('true', $scheduler['killasgroup'] ?? null);
        $this->assertLessThan(10, (int) ($scheduler['stopwaitsecs'] ?? 10));
    }

    /**
     * A program that exits at once more often than `startretries` in a row goes FATAL and stays down after
     * the cause is gone: a full disk stopped the default queue worker for good within eleven seconds. A try
     * waits one second longer than the one before, so this many outlast any outage.
     */
    #[DataProvider('programProvider')]
    public function test_a_program_is_started_again_however_long_it_cannot_run(string $section): void
    {
        $program = $this->sections()[$section];

        $this->assertSame('true', $program['autorestart'] ?? null);
        $this->assertGreaterThanOrEqual(100000, (int) ($program['startretries'] ?? 3), "{$section} gives up after a few quick exits.");
    }

    /**
     * @return array<string, array{string}>
     */
    public static function programProvider(): array
    {
        $programs = array_filter(array_keys(self::parsedSections()), static fn (string $section): bool => str_starts_with($section, 'program:'));

        return array_combine($programs, array_map(static fn (string $section): array => [$section], $programs));
    }

    public function test_retry_after_stays_above_each_worker_timeout(): void
    {
        $this->assertSame(150, config('queue.connections.database.retry_after'));
        $this->assertSame(1900, config('queue.connections.database-long.retry_after'));
        $this->assertSame(3700, config('queue.connections.database-background.retry_after'));
    }

    public function test_sqlite_is_configured_for_concurrent_writers(): void
    {
        $this->assertSame(5000, config('database.connections.sqlite.busy_timeout'));
        $this->assertSame('WAL', config('database.connections.sqlite.journal_mode'));
        $this->assertSame('IMMEDIATE', config('database.connections.sqlite.transaction_mode'));
    }
}
