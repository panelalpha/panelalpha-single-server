<?php

namespace Tests\Feature\ApiKeys;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PanelAlpha\ApiKeys\Abilities;
use PanelAlpha\ApiKeys\ApiKeys;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\UserApiToken;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use PanelAlpha\ClientArea\UserApi\UserApiTokens;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A key's tools and its projects are changed by two routes. Each change starts
 * from the abilities stored when it runs, one change of a key at a time, so a
 * change that answered 200 is never undone by another made at the same time.
 */
final class ApiKeyAbilitiesUpdateTest extends TestCase
{
    use EngineFixtures;
    use RefreshDatabase;

    public function test_a_change_starts_from_the_abilities_stored_when_it_runs(): void
    {
        $this->configureEngine();
        Application::query()->create(['engine_id' => 1, 'engine_username' => 'site1', 'status' => 'active']);
        Application::query()->create(['engine_id' => 1, 'engine_username' => 'site2', 'status' => 'active']);
        $owner = User::factory()->create();
        $id = (int) app(UserApiTokens::class)->create($owner, UserApiKind::MCP, 'Claude', ['backup_list'], null, ['site1', 'site2'])['id'];
        $loadedBefore = UserApiToken::query()->findOrFail($id);

        app(UserApiTokens::class)->updateProjects($owner, $id, ['site2']);
        app(ApiKeys::class)->updateAbilities($loadedBefore, static fn (Abilities $abilities): Abilities => $abilities->withTools(['backup_get']));

        $token = UserApiToken::query()->findOrFail($id);
        $this->assertSame(['site2'], $token->projects);
        $this->assertSame(['backup_get'], Abilities::of($token)->tools());
    }
}
