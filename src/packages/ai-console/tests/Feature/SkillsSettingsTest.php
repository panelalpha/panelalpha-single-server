<?php

namespace Tests\AiConsole\Feature;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Tools\LoadSkill;
use PanelAlpha\AiConsole\Agents\ConsoleAgent;
use PanelAlpha\AiConsole\Models\ConsoleConversation;
use PanelAlpha\AiConsole\Skills\RemoteSkills;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * Which skill the agent gets when several directories have one of the same
 * name (bundled < PanelAlpha's GitHub < the operator's own), and Settings >
 * AI Console's skill list and updates (`GET /api/ai-console`,
 * `PUT /api/ai-console/skills`, `POST /api/ai-console/skills/sync`).
 *
 * The skill updates are new: no legacy Client Area page sends them, so the
 * CA citations name Connect AI, the page the console sits next to.
 */
final class SkillsSettingsTest extends TestCase
{
    use AiConsoleFixtures, EngineFixtures, RefreshDatabase, SkillsFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureConsole();
        $this->setUpSkills();
    }

    protected function tearDown(): void
    {
        $this->tearDownSkills();
        parent::tearDown();
    }

    public function test_a_synced_skill_overrides_the_bundled_one_and_the_operators_own_overrides_both(): void
    {
        $this->writeSkill('bundled', 'deploy-app', 'Bundled deploy.');
        $this->writeSkill('bundled', 'troubleshoot-site', 'Bundled troubleshoot.');
        $this->syncSkills(['deploy-app' => 'GitHub deploy.', 'domains-and-ssl' => 'GitHub domains.']);

        $this->assertSame([
            ['name' => 'deploy-app', 'description' => 'GitHub deploy.', 'source' => 'panelalpha'],
            ['name' => 'domains-and-ssl', 'description' => 'GitHub domains.', 'source' => 'panelalpha'],
            ['name' => 'troubleshoot-site', 'description' => 'Bundled troubleshoot.', 'source' => 'built-in'],
        ], $this->listedSkills());
        $this->assertAgentSkill('deploy-app', 'GitHub deploy.');

        $this->writeSkill('custom', 'deploy-app', 'My own deploy.');

        $this->assertSame(['name' => 'deploy-app', 'description' => 'My own deploy.', 'source' => 'custom'], $this->listedSkills()[0]);
        $this->assertAgentSkill('deploy-app', 'My own deploy.');
        $this->assertAgentSkill('domains-and-ssl', 'GitHub domains.');
        $this->assertSame([$this->skillsRoot.'/custom', $this->skillsRoot.'/remote/'.$this->sha('a'), $this->skillsRoot.'/bundled'], $this->agentDirectories());
    }

    public function test_turned_off_the_agent_and_the_list_fall_back_to_the_bundled_skills(): void
    {
        $this->writeSkill('bundled', 'deploy-app', 'Bundled deploy.');
        $this->syncSkills(['deploy-app' => 'GitHub deploy.']);
        $user = User::factory()->create();

        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:182 (new: Settings > AI Console, Get skill updates)
        $off = $this->actingAs($user)->putJson('/api/ai-console/skills', ['updates' => false]);

        // CA reads: src/frontend/client-area/src/views/account/settings/ai-console/AiConsoleSkills.vue:192 (new: Settings > AI Console, Get skill updates)
        $off->assertOk()
            ->assertJsonPath('data.skill_updates.enabled', false)
            ->assertJsonPath('data.skill_updates.active', false)
            ->assertJsonPath('data.skills.0.source', 'built-in');
        $this->assertSame('false', Setting::get(RemoteSkills::SETTING));
        $this->assertAgentSkill('deploy-app', 'Bundled deploy.');
        $this->assertSame([$this->skillsRoot.'/bundled'], $this->agentDirectories());

        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:182 (new: Settings > AI Console, Get skill updates)
        $on = $this->actingAs($user)->putJson('/api/ai-console/skills', ['updates' => true]);
        // CA reads: src/frontend/client-area/src/views/account/settings/ai-console/AiConsoleSkills.vue:192 (new: Settings > AI Console, Get skill updates)
        $on->assertOk()->assertJsonPath('data.skill_updates.enabled', true)->assertJsonPath('data.skills.0.source', 'panelalpha');
        $this->assertAgentSkill('deploy-app', 'GitHub deploy.');

        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:182 (new: Settings > AI Console, Get skill updates)
        $invalid = $this->actingAs($user)->putJson('/api/ai-console/skills', ['updates' => 'maybe']);
        // CA reads: src/frontend/client-area/src/views/account/settings/ai-console/AiConsoleSkills.vue:204 (new: Settings > AI Console, Get skill updates)
        $invalid->assertStatus(422)->assertJsonValidationErrors('updates');
    }

    public function test_the_page_shows_the_source_commit_and_times(): void
    {
        $this->syncSkills(['deploy-app' => 'GitHub deploy.']);
        $user = User::factory()->create();

        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:163 (new: Settings > AI Console, skills)
        $response = $this->actingAs($user)->getJson('/api/ai-console');

        // CA reads: src/frontend/client-area/src/views/account/settings/ai-console/AiConsoleSkills.vue:192 (new: Settings > AI Console, skills)
        $response->assertOk()
            ->assertJsonPath('data.skill_updates.enabled', true)
            ->assertJsonPath('data.skill_updates.active', true)
            ->assertJsonPath('data.skill_updates.repository', 'panelalpha/agent-skills')
            ->assertJsonPath('data.skill_updates.ref', 'main')
            ->assertJsonPath('data.skill_updates.path', 'panel/skills')
            ->assertJsonPath('data.skill_updates.url', 'https://github.com/panelalpha/agent-skills/tree/main/panel/skills')
            ->assertJsonPath('data.skill_updates.commit', $this->sha('a'))
            ->assertJsonPath('data.skill_updates.commit_url', 'https://github.com/panelalpha/agent-skills/tree/'.$this->sha('a').'/panel/skills')
            ->assertJsonPath('data.skill_updates.error', null)
            ->assertJsonPath('data.skills.0.source', 'panelalpha');
        $this->assertNotNull($response->json('data.skill_updates.synced_at'));
    }

    public function test_check_for_updates_runs_the_sync_and_answers_how_it_ended(): void
    {
        $user = User::factory()->create();
        $sha = $this->sha('a');
        $this->githubSha = $sha;
        $this->githubArchives[$sha] = $this->archive($sha, ['panel/skills/deploy-app/SKILL.md' => $this->skillFile('deploy-app', 'GitHub deploy.')]);

        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:188 (new: Settings > AI Console, Check for updates)
        $updated = $this->actingAs($user)->postJson('/api/ai-console/skills/sync');

        // CA reads: src/frontend/client-area/src/views/account/settings/ai-console/AiConsoleSkills.vue:219 (new: Settings > AI Console, Check for updates)
        $updated->assertOk()
            ->assertJsonPath('result.status', 'updated')
            ->assertJsonPath('result.message', '1 skill installed from aaaaaaa.')
            ->assertJsonPath('data.skill_updates.commit', $sha)
            ->assertJsonPath('data.skills.0.name', 'deploy-app');

        // The repository today: no panel/skills folder yet.
        $next = $this->sha('b');
        $this->githubSha = $next;
        $this->githubArchives[$next] = $this->archive($next, ['engine/skills/create-project/SKILL.md' => $this->skillFile('create-project', 'x')]);

        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:188 (new: Settings > AI Console, Check for updates)
        $failed = $this->actingAs($user)->postJson('/api/ai-console/skills/sync');

        // CA reads: src/frontend/client-area/src/views/account/settings/ai-console/AiConsoleSkills.vue:219 (new: Settings > AI Console, Check for updates)
        $failed->assertOk()
            // Nothing published is no failure: the installed set stays and the page shows no error.
            ->assertJsonPath('result.status', 'unchanged')
            ->assertJsonPath('result.message', 'Nothing is published in panel/skills of panelalpha/agent-skills yet (bbbbbbb); the current skills stay.')
            ->assertJsonPath('data.skill_updates.commit', $sha)
            ->assertJsonPath('data.skill_updates.error', null);

        // An archive GitHub cannot serve is a failure, shown on the page.
        $broken = $this->sha('c');
        $this->githubSha = $broken;
        $this->githubArchives[$broken] = 500;

        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:188 (new: Settings > AI Console, Check for updates)
        $failed = $this->actingAs($user)->postJson('/api/ai-console/skills/sync');

        // CA reads: src/frontend/client-area/src/views/account/settings/ai-console/AiConsoleSkills.vue:219 (new: Settings > AI Console, Check for updates)
        $failed->assertOk()
            ->assertJsonPath('result.status', 'failed')
            ->assertJsonPath('data.skill_updates.commit', $sha)
            ->assertJsonPath('data.skill_updates.error', 'GitHub answered HTTP 500 for the archive of ccccccc.');
    }

    public function test_check_for_updates_needs_the_switch_on_and_is_rate_limited(): void
    {
        $user = User::factory()->create();
        Setting::set(RemoteSkills::SETTING, 'false');

        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:188 (new: Settings > AI Console, Check for updates)
        $off = $this->actingAs($user)->postJson('/api/ai-console/skills/sync');

        // CA reads: src/frontend/client-area/src/views/account/settings/ai-console/AiConsoleSkills.vue:223 (new: Settings > AI Console, Check for updates)
        $off->assertStatus(422)->assertJson(['message' => 'Turn on skill updates from PanelAlpha first.']);
        Http::assertNothingSent();

        Setting::set(RemoteSkills::SETTING, 'true');
        $this->githubSha = null;
        // Three a minute, the refused call above included.
        $statuses = [];
        for ($i = 0; $i < 3; $i++) {
            // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:188 (new: Settings > AI Console, Check for updates)
            $statuses[] = $this->actingAs($user)->postJson('/api/ai-console/skills/sync')->status();
        }

        $this->assertSame([200, 200, 429], $statuses);
        $this->assertCount(2, Http::recorded(static fn (Request $request): bool => str_contains($request->url(), 'api.github.com')));
    }

    public function test_only_a_single_user_panel_changes_the_skill_updates_here(): void
    {
        $user = User::factory()->create();
        $this->bindMultiUserEdition([]);

        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:182 (new: Settings > AI Console, Get skill updates)
        $toggle = $this->actingAs($user)->putJson('/api/ai-console/skills', ['updates' => false]);
        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:188 (new: Settings > AI Console, Check for updates)
        $sync = $this->actingAs($user)->postJson('/api/ai-console/skills/sync');

        $toggle->assertForbidden();
        $sync->assertForbidden();
        $this->assertNull(Setting::get(RemoteSkills::SETTING));
        Http::assertNothingSent();

        // The list stays readable for everyone.
        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:163 (new: the AI Console page)
        $state = $this->actingAs($user)->getJson('/api/ai-console');
        // CA reads: src/frontend/client-area/src/views/account/settings/SettingsView.vue:780 (new: the AI Console page)
        $state->assertOk()->assertJsonPath('data.can_configure', false)->assertJsonPath('data.skill_updates.enabled', true);
    }

    public function test_a_guest_gets_401(): void
    {
        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:182 (new: Settings > AI Console, Get skill updates)
        $this->putJson('/api/ai-console/skills', ['updates' => false])->assertUnauthorized();
        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:188 (new: Settings > AI Console, Check for updates)
        $this->postJson('/api/ai-console/skills/sync')->assertUnauthorized();
        Http::assertNothingSent();
    }

    /**
     * Sync commit `aaaa…` with these skills (name => description).
     *
     * @param  array<string, string>  $skills
     */
    private function syncSkills(array $skills): void
    {
        $sha = $this->sha('a');
        $files = [];
        foreach ($skills as $name => $description) {
            $files["panel/skills/{$name}/SKILL.md"] = $this->skillFile($name, $description);
        }
        $this->githubSha = $sha;
        $this->githubArchives[$sha] = $this->archive($sha, $files);
        $this->assertSame('updated', $this->sync()->status);
    }

    /**
     * @return list<string>
     */
    private function agentDirectories(): array
    {
        return array_values([...(new ConsoleAgent(new ConsoleConversation))->skills()]);
    }

    /** The description laravel/ai's `LoadSkill` gives the agent for that skill. */
    private function assertAgentSkill(string $name, string $description): void
    {
        $tool = new LoadSkill($this->agentDirectories());
        $this->assertStringContainsString("- {$name}: {$description}", (string) $tool->description());
    }

    /**
     * @return list<mixed>
     */
    private function listedSkills(): array
    {
        $user = User::factory()->create();
        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:163 (new: Settings > AI Console, skills)
        $response = $this->actingAs($user)->getJson('/api/ai-console');
        $response->assertOk();

        return array_values((array) $response->json('data.skills'));
    }
}
