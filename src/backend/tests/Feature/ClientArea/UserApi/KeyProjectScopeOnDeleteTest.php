<?php

namespace Tests\Feature\ClientArea\UserApi;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\McpToken;
use PanelAlpha\ClientArea\Models\UserApiToken;
use PanelAlpha\ClientArea\Projects\MirrorRow;
use PanelAlpha\ClientArea\UserApi\UserApiAccess;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use PanelAlpha\ClientArea\UserApi\UserApiTokens;
use Tests\TestCase;

/**
 * A key limited to a project names it by its Engine username. A new project
 * on the same domain gets the same username, so a key limited to a deleted
 * project would reach the new one. The deleted project leaves
 * every key's limit; a key left with none reaches nothing.
 */
final class KeyProjectScopeOnDeleteTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_deleted_project_leaves_the_key_limits_and_a_new_project_with_its_username_is_not_reached(): void
    {
        Http::preventStrayRequests();
        // The Connect AI scope sync is queued on the same event; it calls the Engine.
        Queue::fake();
        $owner = User::factory()->create();
        $shop = Application::query()->create(['engine_id' => 1, 'engine_username' => 'huntverify1', 'status' => 'active']);
        Application::query()->create(['engine_id' => 1, 'engine_username' => 'blog', 'status' => 'active']);

        $tokens = app(UserApiTokens::class);
        $tokens->create($owner, UserApiKind::REST, 'only-shop', null, null, ['huntverify1']);
        $tokens->create($owner, UserApiKind::MCP, 'shop-and-blog', null, null, ['huntverify1', 'blog']);
        $tokens->create($owner, UserApiKind::REST, 'every-project', null, null, null);
        $connectAi = McpToken::query()->create(['user_id' => $owner->id, 'engine_id' => 1, 'engine_token_id' => 5, 'name' => 'Claude', 'projects' => ['huntverify1']]);

        MirrorRow::forget($shop);

        $onlyShop = $this->token('only-shop');
        $this->assertSame([], $onlyShop->projects);
        $this->assertFalse(UserApiAccess::reaches($onlyShop, 'huntverify1'));
        $this->assertSame(['blog'], $this->token('shop-and-blog')->projects);
        $this->assertNull($this->token('every-project')->projects);
        $this->assertSame([], $connectAi->refresh()->projects);

        // The same domain again: a new project with the deleted one's username.
        Application::query()->create(['engine_id' => 1, 'engine_username' => 'huntverify1', 'status' => 'active']);

        $this->assertFalse(UserApiAccess::reaches($this->token('only-shop'), 'huntverify1'));
        $this->assertFalse(UserApiAccess::reaches($this->token('shop-and-blog'), 'huntverify1'));
        $this->assertTrue(UserApiAccess::reaches($this->token('shop-and-blog'), 'blog'));
        $this->assertTrue(UserApiAccess::reaches($this->token('every-project'), 'huntverify1'));
    }

    private function token(string $name): UserApiToken
    {
        return UserApiToken::query()->where('name', $name)->sole();
    }
}
