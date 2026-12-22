<?php

namespace Tests\Unit\ClientArea\Support;

use PanelAlpha\ClientArea\Contracts\CommunityPanel;
use PanelAlpha\ClientArea\Support\EngineText;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A backup store's failure names the operator's host, port, bucket and paths.
 * A client who is not the operator reads what happened without them.
 */
final class EngineTextBackupStoreTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function failures(): array
    {
        return [
            // Engine: core/app/Integrations/Storage/Ftp.php:64-176
            'an object that could not be written' => ['Backup failed: Could not write backup object: site1/7/home.tar.gz: Unable to connect to host store.internal at port 2222.', 'Backup failed: '.EngineText::BACKUP_NOT_STORED],
            // Engine: core/app/Integrations/Storage/Local.php:54-170
            'an object that is gone' => ['Backup object not found: /opt/panelalpha/backups/local/site1/7/home.tar.gz', EngineText::BACKUP_FILES_GONE],
            // Engine: core/app/Lib/Backup/Stored/ProjectBackupLocation.php:63
            'a backup that is gone' => ["No backup 7 of 'site1' with a manifest.json in this store.", EngineText::BACKUP_FILES_GONE],
            // Engine: core/app/Integrations/Storage/S3.php:54-125
            'a bucket that refused' => ['Error executing "ListObjectsV2" on "https://backups.internal/bucket?prefix=site1"; AWS HTTP error', EngineText::BACKUP_STORE_FAILED],
            // Engine: core/app/Integrations/Storage/StorageUnavailableException.php:17
            'a store that was not read' => ["The backup storage could not be read for 'site1/7': store.internal timed out", EngineText::BACKUP_STORE_FAILED],
        ];
    }

    #[DataProvider('failures')]
    public function test_a_client_reads_no_store_details(string $engine, string $client): void
    {
        $this->community(false);

        $this->assertSame($client, EngineText::forClient($engine));
    }

    public function test_the_operator_of_a_community_panel_reads_the_engines_words(): void
    {
        $this->community(true);

        foreach (array_column(self::failures(), 0) as $engine) {
            $this->assertSame($engine, EngineText::forClient($engine));
        }
    }

    public function test_other_failures_keep_their_text(): void
    {
        $this->community(false);

        foreach (['Unable to connect to the database.', 'npm ERR! Error executing "build"', 'The backup is still running.'] as $text) {
            $this->assertSame($text, EngineText::forClient($text));
        }
    }

    private function community(bool $active): void
    {
        $this->app->instance(CommunityPanel::class, new class($active) implements CommunityPanel
        {
            public function __construct(private readonly bool $active) {}

            public function active(): bool
            {
                return $this->active;
            }
        });
    }

    public function test_a_log_line_keeps_its_json_and_loses_the_containers_name(): void
    {
        $this->community(false);
        $worded = static fn (string $line): mixed => EngineText::logLinesForClient([['id' => 1, 'log' => $line]])[0]['log'];
        $line = '{"ts":1,"stage":null,"level":"warning","msg":"Retention kept backup 3: backup container \'NAS #6\' is read-only."}';

        $this->assertSame('{"ts":1,"stage":null,"level":"warning","msg":"Retention kept backup 3: the backup storage is read-only."}', $worded($line));
        $this->assertSame('{"ts":2,"msg":"Capturing the files"}', $worded('{"ts":2,"msg":"Capturing the files"}'));
        $this->assertSame('The backup storage is read-only; this run was skipped.', EngineText::forClient("Backup container 'NAS #6' is read-only; this run was skipped."));
    }
}
