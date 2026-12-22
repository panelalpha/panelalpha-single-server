<?php

namespace Tests\Feature\ClientArea\Deploy;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Jobs\WordPress\InstallWordPressJob;
use PanelAlpha\ClientArea\Models\WordPressInstall;
use PanelAlpha\ClientArea\Support\VirtualService;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * WordPress (`is_email()`) takes ASCII addresses only, while the panel lets a
 * user have an IDN address: the install hands WordPress the punycode form, and
 * an address with no ASCII form is a 422 before anything is queued.
 */
class InstallNonAsciiAdminEmailTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    public function test_the_users_idn_address_goes_to_wordpress_as_punycode(): void
    {
        Queue::fake();
        $user = User::factory()->create(['email' => 'owner@ąęść.pl']);
        $application = $this->domainStepProject($user);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171 (POST /instances/install)
        $this->actingAs($user)->postJson('/api/projects/install', [
            'service_id' => VirtualService::ID, 'domain_id' => $application->id,
        ])->assertCreated();

        $this->assertSame('owner@xn--2dae7c0o.pl', $application->refresh()->wordpressInstall?->params['admin_email']);
        Queue::assertPushed(InstallWordPressJob::class, 1);
    }

    public function test_a_typed_idn_address_goes_to_wordpress_as_punycode(): void
    {
        Queue::fake();
        $user = User::factory()->create(['email' => 'owner@example.com']);
        $application = $this->domainStepProject($user);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171 (POST /instances/install)
        $this->actingAs($user)->postJson('/api/projects/install', [
            'service_id' => VirtualService::ID, 'domain_id' => $application->id, 'admin_email' => 'admin@żółw.pl',
        ])->assertCreated();

        $this->assertSame('admin@'.idn_to_ascii('żółw.pl', IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46), $application->refresh()->wordpressInstall?->params['admin_email']);
    }

    public function test_a_non_ascii_local_part_is_refused_before_anything_is_queued(): void
    {
        Queue::fake();
        $user = User::factory()->create(['email' => 'zażółć@example.com']);
        $application = $this->domainStepProject($user);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171 (POST /instances/install)
        $this->actingAs($user)
            ->postJson('/api/projects/install', ['service_id' => VirtualService::ID, 'domain_id' => $application->id])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/onboarding/onboarding.store.ts:407 (the install call's error alert)
            ->assertJsonValidationErrors('admin_email');

        $this->assertSame(WordPressInstall::FAILED, $application->refresh()->wordpressInstall?->status);
        Queue::assertNotPushed(InstallWordPressJob::class);
    }
}
