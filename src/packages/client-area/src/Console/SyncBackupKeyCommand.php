<?php

namespace PanelAlpha\ClientArea\Console;

use Illuminate\Console\Command;
use PanelAlpha\ClientArea\BackupKey\BackupKeyRefusal;
use PanelAlpha\ClientArea\BackupKey\BackupKeys;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * Brings every Engine in step with the panel's backup key
 * ({@see BackupKeys::sync()}): scheduled every five minutes, so an Engine that
 * was added, updated to a release that takes a key, reinstalled, or that lost
 * its keys (`unreadable`) is given them within minutes. Prints fingerprints
 * and states only, never a key.
 */
final class SyncBackupKeyCommand extends Command
{
    public const string NAME = 'backup-key:sync';

    protected $signature = self::NAME;

    protected $description = 'Give every Engine the panel\'s backup key and record what each one holds';

    public function handle(BackupKeys $keys): int
    {
        try {
            $keys->sync();
        } catch (BackupKeyRefusal $e) {
            // Another change to the keys is running; it brings the Engines in step itself.
            $this->warn($e->getMessage());

            return self::SUCCESS;
        }
        $status = $keys->status();
        $this->line('Backup key: '.$status['state'].($status['fingerprint'] === null ? '' : ' ('.$status['fingerprint'].')'));
        foreach ($status['engines'] as $engine) {
            $error = Payload::nullableString($engine['error'] ?? null);
            $this->line('  Engine #'.Payload::string($engine['engine_id'] ?? '').': '.Payload::string($engine['status'] ?? '').($error === null ? '' : ' - '.$error));
        }

        return self::SUCCESS;
    }
}
