<?php

namespace Tests\Feature\ClientArea;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PanelAlpha\ClientArea\Models\WordPressInstall;
use PanelAlpha\ClientArea\Projects\RunState;
use PanelAlpha\ClientArea\Support\EngineText;
use Tests\TestCase;

/**
 * An Engine refusal that names a non-ASCII address (WP-CLI's "The '…' email
 * address is invalid.") reaches the project list, the project page and the
 * failure notification whole and as valid UTF-8; "ą" ends in the byte 0x85,
 * which a byte-wise line split takes for a line break.
 */
class NonAsciiEngineTextTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const string REFUSAL = "Error: The 'owner@ąęść.pl' email address is invalid.";

    public function test_a_failed_install_naming_a_non_ascii_address_keeps_the_project_list_readable(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'idnsite');
        WordPressInstall::query()->create([
            'application_id' => $application->id,
            'status' => WordPressInstall::FAILED,
            'params' => [],
            'error' => self::REFUSAL,
        ]);

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37 (the CA lists `/instances`, rewritten to `/projects`)
            ->getJson('/api/projects')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/entities/project/run-state.ts:19
            ->assertJsonPath('data.0.status_warnings', ['The installation failed: '.self::REFUSAL]);

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/views/projects/project/instance.api.ts:131
            ->getJson("/api/projects/{$application->id}")
            ->assertOk()
            // CA reads: src/frontend/client-area/src/entities/project/run-state.ts:19
            ->assertJsonPath('data.status_warnings', ['The installation failed: '.self::REFUSAL]);
    }

    public function test_the_warning_keeps_the_whole_non_ascii_line(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'idnsite2');
        WordPressInstall::query()->create([
            'application_id' => $application->id,
            'status' => WordPressInstall::FAILED,
            'params' => [],
            'error' => self::REFUSAL."\nsecond line",
        ]);

        $this->assertSame(['The installation failed: '.self::REFUSAL], RunState::warnings($application->fresh() ?? $application));
    }

    public function test_invalid_utf8_in_engine_text_comes_out_as_valid_utf8(): void
    {
        $broken = "Error: The 'owner@\xC4' email address is invalid.";

        foreach ([EngineText::sanitize($broken), EngineText::redact($broken), EngineText::present($broken)] as $text) {
            $this->assertTrue(mb_check_encoding($text, 'UTF-8'));
            $this->assertNotFalse(json_encode($text));
            $this->assertStringContainsString('email address is invalid.', $text);
        }
    }
}
