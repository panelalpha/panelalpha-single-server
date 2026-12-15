<?php

namespace Tests\Feature\Mail;

use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * `artisan migrate` against an empty database, with and without the Engine's
 * mail relay (`PA_SMTP_HOST`): booting must not read the settings table it creates.
 */
final class FreshInstallWithMailRelayTest extends TestCase
{
    /** @var list<string> */
    private array $databases = [];

    protected function tearDown(): void
    {
        foreach ($this->databases as $database) {
            @unlink($database);
        }
        parent::tearDown();
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function relays(): array
    {
        return [
            'the Engine hands a mail relay' => [['PA_SMTP_HOST' => TestNetwork::PRIVATE_10, 'PA_SMTP_PORT' => '25']],
            'no mail relay' => [[]],
        ];
    }

    /**
     * @param  array<string, string>  $relay
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('relays')]
    public function test_the_first_boot_migrates_an_empty_database(array $relay): void
    {
        $database = tempnam(sys_get_temp_dir(), 'fresh-install-').'.sqlite';
        touch($database);
        $this->databases[] = $database;

        $process = new Process(['php', base_path('artisan'), 'migrate', '--force', '--no-interaction'], base_path(), [
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => $database,
            'DB_QUEUE_CONNECTION' => 'sqlite',
            'APP_URL' => 'https://panel.example.com',
            'PA_SMTP_HOST' => '',
            ...$relay,
        ]);
        $process->setTimeout(300);
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        $this->assertStringNotContainsString('no such table', $process->getOutput().$process->getErrorOutput());

        config(['database.connections.fresh_install' => ['driver' => 'sqlite', 'database' => $database, 'foreign_key_constraints' => true]]);
        $this->assertTrue(DB::connection('fresh_install')->getSchemaBuilder()->hasTable('settings'));
        DB::purge('fresh_install');
    }
}
