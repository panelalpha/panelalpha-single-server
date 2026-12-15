<?php

namespace PanelAlpha\AiConsole\Console;

use Illuminate\Console\Command;
use PanelAlpha\AiConsole\Skills\SkillsSync;
use PanelAlpha\AiConsole\Skills\SyncResult;

/**
 * Download the console's skills from PanelAlpha's GitHub repository when the
 * branch moved (hourly; Settings > AI Console > Check for updates runs the
 * same). A failure keeps the current skills and is logged as a warning.
 *
 * The scheduler runs it with `--scheduled`: the failure is in the log and on
 * the Settings page already, so the run ends with success instead of being
 * reported once more, as an error, every hour GitHub cannot be reached.
 */
final class SyncSkillsCommand extends Command
{
    protected $signature = 'ai-console:skills:sync {--scheduled : End with success when the check failed (the failure is logged and shown in Settings)}';

    protected $description = 'Download the AI Console skills from PanelAlpha\'s GitHub repository when they changed';

    public function handle(SkillsSync $sync): int
    {
        $result = $sync->run();

        if ($result->status === SyncResult::FAILED) {
            $this->warn($result->message);

            return $this->option('scheduled') ? self::SUCCESS : self::FAILURE;
        }
        $this->info($result->message);

        return self::SUCCESS;
    }
}
