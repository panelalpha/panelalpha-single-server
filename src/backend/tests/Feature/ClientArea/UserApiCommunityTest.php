<?php

namespace Tests\Feature\ClientArea;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PanelAlpha\ClientArea\Access\CommunityOwnerApiPolicy;
use PanelAlpha\ClientArea\Contracts\UserApiPolicy;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use PanelAlpha\ClientArea\UserApi\UserApiRegistrar;
use Tests\TestCase;

/**
 * The Community panel's user API: the controller's default policy gives the
 * owner REST and MCP (the owner's switches are the panel's gate). Its calls
 * are `FreeUserApiTest`'s.
 */
class UserApiCommunityTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_default_policy_gives_the_community_owner_rest_and_mcp(): void
    {
        $user = User::factory()->create();
        $application = Application::query()->create(['engine_id' => 1, 'engine_username' => 'site1', 'status' => 'active']);
        $policy = app(UserApiPolicy::class);

        $this->assertInstanceOf(CommunityOwnerApiPolicy::class, $policy);
        foreach (UserApiKind::ALL as $kind) {
            $this->assertTrue($policy->enabled($user, $kind));
            $this->assertTrue($policy->enabledForProject($user, $application, $kind));
            $this->assertTrue($policy->enabledForService($user, 1, $kind));
        }
        $this->assertFalse($policy->enabled($user, 'other'));
        $this->assertTrue($policy->active($user));
        $this->assertTrue(UserApiRegistrar::mounted());
    }
}
