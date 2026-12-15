<?php

namespace Tests\Feature\ClientArea\Deploy;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Http\Requests\Project\InstallWordPressRequest;
use PanelAlpha\ClientArea\Jobs\WordPress\InstallWordPressJob;
use PanelAlpha\ClientArea\Support\VirtualService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * `POST /projects/install` installs WordPress only: another `type` is a 422 and
 * installs nothing; `wordpress` and no type are accepted.
 */
class InstallTypeTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    #[DataProvider('otherTypes')]
    public function test_another_project_type_is_refused_and_nothing_is_installed(string $type): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->domainStepProject($user);
        $siteName = $application->site_name;

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171 (POST /instances/install; new: an API caller adds `type`)
        $this->actingAs($user)
            ->postJson('/api/projects/install', [
                'service_id' => VirtualService::ID,
                'domain_id' => $application->id,
                'name' => 'Not WordPress',
                'type' => $type,
            ])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/onboarding/onboarding.store.ts:391 (the refusal is the alert)
            ->assertJsonPath('errors.type.0', InstallWordPressRequest::TYPE_NOT_WORDPRESS);

        Queue::assertNotPushed(InstallWordPressJob::class);
        $this->assertSame($siteName, $application->fresh()?->site_name);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function otherTypes(): array
    {
        return [
            'custom' => ['custom'],
            'compose' => ['compose'],
            'archive' => ['archive'],
            'banana' => ['banana'],
        ];
    }

    public function test_the_wordpress_type_still_installs_wordpress(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->domainStepProject($user);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171 (POST /instances/install; new: an API caller adds `type`)
        $this->actingAs($user)
            ->postJson('/api/projects/install', [
                'service_id' => VirtualService::ID,
                'domain_id' => $application->id,
                'name' => 'Blog',
                'type' => 'wordpress',
            ])
            ->assertStatus(201);

        Queue::assertPushed(InstallWordPressJob::class);
    }
}
