<?php

namespace Tests\Feature\ClientArea\WordPress;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A backup note with NUL, other control or text-direction characters is
 * refused, as other names shown in a list are; the textarea's line breaks and
 * tabs stay allowed.
 */
final class BackupNoteCharactersTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    /**
     * @return array<string, array{string, string}>
     */
    public static function unshowableNotes(): array
    {
        return [
            'NUL in note' => ['note', "l1\nl2\r\n\u{0000}\u{202E}\u{2066}bidi\u{0007}"],
            'NUL in backupNote' => ['backupNote', "before\u{0000}after"],
            'bell' => ['backupNote', "ring\u{0007}"],
            'right-to-left override' => ['backupNote', "abc\u{202E}fdp.exe"],
            'isolate' => ['note', "\u{2066}hidden\u{2069}"],
            'C1 control' => ['backupNote', "next\u{0085}line"],
        ];
    }

    #[DataProvider('unshowableNotes')]
    public function test_a_note_with_control_or_bidi_characters_is_refused(string $field, string $note): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1', ['details' => ['template' => 'dind']]);
        Queue::fake();
        Http::fake([
            // Defensive (not an Engine shape): any Engine call is a failure of the refusal
            'engine.example.com/api/*' => Http::response(['data' => []]),
        ]);

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:131
            ->postJson("/api/projects/{$application->id}/wordpress/backups", ['backupDirectory' => true, 'backupDatabase' => true, $field => $note])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/entities/project/instance-backups.api.ts:131 (the error)
            ->assertJsonPath("errors.{$field}.0", 'The note may not contain control or text-direction characters.');

        Http::assertNotSent(static fn (HttpRequest $request): bool => $request->method() === 'POST');
        Queue::assertNothingPushed();
    }

    public function test_line_breaks_and_tabs_of_the_textarea_are_kept(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1', ['details' => ['template' => 'dind']]);
        Queue::fake();
        Http::fake([
            // Defensive (not an Engine shape): the request only has to pass validation
            'engine.example.com/api/*' => Http::response(['data' => []]),
        ]);

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:131
            ->postJson("/api/projects/{$application->id}/wordpress/backups", ['backupDirectory' => true, 'backupDatabase' => true, 'backupNote' => "Before update\r\n\tplugins: 3\nZażółć"])
            ->assertJsonMissingValidationErrors(['backupNote', 'note']);
    }
}
