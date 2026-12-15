<?php

namespace Tests\Feature\ClientArea;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PanelAlpha\ClientArea\Models\WordPressInstall;
use PanelAlpha\ClientArea\Projects\RunState;
use Tests\TestCase;

/**
 * A classic project whose panel-run "Install WordPress" failed runs with
 * errors, although the Engine's deploy succeeded and serves its placeholder
 * page; the warning says the install failed.
 */
class WordPressInstallRunStateTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    public function test_a_failed_wordpress_install_runs_with_errors(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'h23alim');
        $this->assertSame('active', RunState::displayStatus($application));

        WordPressInstall::query()->create([
            'application_id' => $application->id,
            'status' => WordPressInstall::FAILED,
            'params' => [],
            'error' => null,
        ]);
        $application->unsetRelation('wordpressInstall');

        $this->assertSame('active', (string) $application->status);
        $this->assertSame(RunState::RUNNING_WITH_ERRORS, RunState::displayStatus($application));
        $this->assertSame([RunState::INSTALL_FAILED], RunState::warnings($application));
    }

    public function test_the_failure_text_of_the_install_is_the_warning(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'h23alim2');
        WordPressInstall::query()->create([
            'application_id' => $application->id,
            'status' => WordPressInstall::FAILED,
            'params' => [],
            'error' => "WordPress could not be downloaded.\nsecond line",
        ]);

        $warnings = RunState::warnings($application->fresh() ?? $application);

        $this->assertCount(1, $warnings);
        $this->assertStringStartsWith('The installation failed', $warnings[0]);
        $this->assertStringNotContainsString('second line', $warnings[0]);
    }

    public function test_an_install_that_runs_or_finished_leaves_the_project_active(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'h23alim3');
        $install = WordPressInstall::query()->create([
            'application_id' => $application->id,
            'status' => WordPressInstall::IN_PROGRESS,
            'params' => [],
        ]);

        $this->assertSame('active', RunState::displayStatus($application->fresh() ?? $application));

        $install->update(['status' => WordPressInstall::FINISHED]);

        $this->assertSame('active', RunState::displayStatus($application->fresh() ?? $application));
        $this->assertSame([], RunState::warnings($application->fresh() ?? $application));
    }
}
