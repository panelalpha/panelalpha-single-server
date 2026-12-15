<?php

namespace Tests\Feature\ClientArea\Labels;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PanelAlpha\ClientArea\Models\Label;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A label title with a NUL or another control character could not be deleted
 * or assigned by the title as sent, so creation refuses it with the rule key
 * names use; such a label stored earlier stays deletable.
 */
final class LabelTitleCharactersTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('unshowableTitles')]
    public function test_a_label_title_with_a_control_character_is_refused(string $title): void
    {
        // CA: src/frontend/client-area/src/entities/label/labels.api.ts:26
        $this->actingAs(User::factory()->create())
            ->postJson('/api/labels', ['title' => $title, 'color' => '#ffffff'])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/entities/label/ui/InstanceLabels.vue:265 (the error stays inline in the Add panel)
            ->assertJsonValidationErrors(['title']);

        $this->assertSame(0, Label::query()->count());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unshowableTitles(): array
    {
        return [
            'NUL' => ["prod\u{0000}tail"],
            'tab' => ["prod\ttail"],
            'right-to-left override' => ["prod\u{202E}tail"],
        ];
    }

    public function test_an_ordinary_unicode_title_is_still_created_and_a_stored_one_stays_deletable(): void
    {
        $user = User::factory()->create();

        // CA: src/frontend/client-area/src/entities/label/labels.api.ts:26
        $this->actingAs($user)
            ->postJson('/api/labels', ['title' => 'Prod 🎉 עברית', 'color' => '#ffffff'])
            ->assertOk();

        // A title stored before the rule can still be deleted as stored.
        Label::query()->create(['user_id' => $user->id, 'title' => "old\u{0007}one", 'color' => '#000000']);
        // CA: src/frontend/client-area/src/entities/label/labels.api.ts:47
        $this->actingAs($user)
            ->deleteJson('/api/labels', ['title' => "old\u{0007}one"])
            ->assertOk();

        $this->assertSame(['Prod 🎉 עברית'], Label::query()->pluck('title')->all());
    }
}
