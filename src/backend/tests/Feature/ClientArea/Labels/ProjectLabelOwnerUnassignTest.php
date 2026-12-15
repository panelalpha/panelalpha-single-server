<?php

namespace Tests\Feature\ClientArea\Labels;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PanelAlpha\ClientArea\Models\ApplicationLabel;
use PanelAlpha\ClientArea\Models\Label;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * Only the caller's own label comes off a project; another user's (seen by a
 * collaborator, or by the next owner after a move) is "Label not found." and stays.
 */
class ProjectLabelOwnerUnassignTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    public function test_another_users_label_does_not_come_off_the_project(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $other = Label::query()->create(['user_id' => User::factory()->create()->id, 'title' => 'secret', 'color' => '#ff0000']);
        ApplicationLabel::query()->create(['application_id' => $application->id, 'label_id' => $other->id, 'title' => 'secret', 'color' => '#ff0000']);

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/entities/label/labels.api.ts:41
            ->deleteJson("/api/projects/{$application->id}/labels", ['title' => 'secret', 'color' => '#ff0000'])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/entities/label/ui/InstanceLabels.vue:254
            ->assertJsonPath('errors.title.0', 'Label not found.');

        // A label of the caller's own with the same title does not make the other user's one theirs.
        Label::query()->create(['user_id' => $user->id, 'title' => 'secret', 'color' => '#00ff00']);
        $this->actingAs($user)
            // CA: src/frontend/client-area/src/entities/label/labels.api.ts:41
            ->deleteJson("/api/projects/{$application->id}/labels", ['title' => 'secret', 'color' => '#00ff00'])
            ->assertStatus(422);

        $this->assertDatabaseHas('application_labels', ['application_id' => $application->id, 'label_id' => $other->id, 'title' => 'secret']);
    }
}
