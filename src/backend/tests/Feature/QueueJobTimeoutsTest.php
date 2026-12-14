<?php

namespace Tests\Feature;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use ReflectionClass;
use ReflectionNamedType;
use Tests\TestCase;
use Throwable;

/**
 * A queued job's own `$timeout` overrides the worker's `--timeout`, so a job
 * that allows itself more than its worker would hold that worker as long.
 * Every job the panel's packages queue is built here as its constructor sets
 * it up, and its connection, queue and timeout must fit one of the three
 * workers, as src/config/supervisord.conf runs them ({@see SupervisorConfigTest}):
 * fast (`database`, the default connection; 120 s), long (`database-long`;
 * 1800 s) and background (`database-background`; 3600 s).
 */
final class QueueJobTimeoutsTest extends TestCase
{
    /**
     * The workers of src/config/supervisord.conf by connection: the queues
     * each reads and its --timeout. The fast worker's connection is also the
     * default one, so a job that names no queue lands there.
     *
     * @return array<string, array{queues: list<string|null>, timeout: int}>
     */
    private static function workers(): array
    {
        $workers = [];
        $config = (string) file_get_contents(base_path('../config/supervisord.conf'));
        preg_match_all('/^command=\S+ \S+artisan queue:work (\S+) --queue=(\S+) .*--timeout=(\d+)/m', $config, $programs, PREG_SET_ORDER);
        // Several programs can read one connection (`long` and `installs`):
        // their queues add up, and the shortest timeout is the one a job must fit.
        foreach ($programs as [, $connection, $queues, $timeout]) {
            $workers[$connection] = [
                'queues' => [...($workers[$connection]['queues'] ?? []), ...explode(',', $queues)],
                'timeout' => min((int) $timeout, $workers[$connection]['timeout'] ?? PHP_INT_MAX),
            ];
        }
        if (isset($workers['database'])) {
            $workers['database']['queues'][] = null;
        }

        return $workers;
    }

    public function test_every_queued_job_fits_the_worker_that_runs_it(): void
    {
        $workers = self::workers();
        $this->assertSame(['database', 'database-long', 'database-background'], array_keys($workers));
        $this->assertSame(120, $workers['database']['timeout']);
        $offenders = [];
        $checked = 0;
        foreach (self::queuedClasses() as $class) {
            try {
                $job = self::build($class);
            } catch (Throwable $e) {
                $offenders[] = "{$class}: could not be built here ({$e->getMessage()})";

                continue;
            }
            $checked++;
            $connection = is_string($job->connection ?? null) ? $job->connection : 'database';
            $queue = is_string($job->queue ?? null) ? $job->queue : null;
            $timeout = property_exists($job, 'timeout') && is_int($job->timeout) ? $job->timeout : null;

            $worker = $workers[$connection] ?? null;
            if ($worker === null) {
                $offenders[] = "{$class}: connection {$connection} has no worker";

                continue;
            }
            if (! in_array($queue, $worker['queues'], true)) {
                $offenders[] = "{$class}: queue ".($queue ?? 'null')." is not one the {$connection} worker reads";
            }
            if ($timeout !== null && $timeout > $worker['timeout']) {
                $offenders[] = "{$class}: \$timeout {$timeout} > the {$connection} worker's {$worker['timeout']} s";
            }
        }

        $this->assertGreaterThan(20, $checked, 'The scan found the queued jobs.');
        $this->assertSame([], $offenders, "Move the job to the worker its timeout needs, or shorten it:\n".implode("\n", $offenders));
    }

    /**
     * @return list<class-string>
     */
    private static function queuedClasses(): array
    {
        $roots = array_merge([base_path('app')], glob(base_path('../packages/*/src'), GLOB_ONLYDIR) ?: []);
        $classes = [];
        foreach ($roots as $root) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (! $file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                    continue;
                }
                $code = (string) file_get_contents($file->getPathname());
                if (! str_contains($code, 'ShouldQueue')
                    || preg_match('/^namespace\s+([^;]+);/m', $code, $namespace) !== 1
                    || preg_match('/^(?:final\s+|abstract\s+|readonly\s+)*class\s+(\w+)/m', $code, $name) !== 1) {
                    continue;
                }
                $class = $namespace[1].'\\'.$name[1];
                if (! class_exists($class)) {
                    continue;
                }
                $reflection = new ReflectionClass($class);
                if ($reflection->isAbstract() || ! $reflection->implementsInterface(ShouldQueue::class)) {
                    continue;
                }
                $classes[] = $class;
            }
        }
        sort($classes);

        return $classes;
    }

    /**
     * The job as its constructor sets it up, from stand-in arguments.
     *
     * @param  class-string  $class
     */
    private static function build(string $class): object
    {
        $reflection = new ReflectionClass($class);
        $constructor = $reflection->getConstructor();
        if ($constructor === null) {
            return $reflection->newInstance();
        }

        $arguments = [];
        foreach ($constructor->getParameters() as $parameter) {
            if ($parameter->isDefaultValueAvailable()) {
                break;
            }
            $type = $parameter->getType();
            if ($type instanceof ReflectionNamedType && $type->allowsNull()) {
                $arguments[] = null;

                continue;
            }
            $name = $type instanceof ReflectionNamedType ? $type->getName() : 'mixed';
            $arguments[] = match (true) {
                $name === 'int' => 1,
                $name === 'string', $name === 'mixed' => 'x',
                $name === 'bool' => false,
                $name === 'float' => 1.0,
                $name === 'array' => [],
                enum_exists($name) => $name::cases()[0],
                is_subclass_of($name, Model::class) => new $name,
                default => app($name),
            };
        }

        return $reflection->newInstanceArgs($arguments);
    }
}
