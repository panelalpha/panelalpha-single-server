<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PanelAlpha\ClientArea\Access\Capability;
use PanelAlpha\ClientArea\Access\CommunityCapabilities;
use PanelAlpha\ClientArea\Contracts\ClientAreaCapabilities;
use PanelAlpha\ClientArea\Contracts\PanelUser;
use Tests\TestCase;

/**
 * `/home` `app.capabilities`: what the Client Area offers on this panel, to
 * this user ({@see ClientAreaCapabilities}).
 *
 * Contract:
 * - Every answer carries every key of {@see Capability::ALL}, for a guest and
 *   a user alike, so the Client Area never guesses what an absent key means.
 * - The Community panel gets the Community map: its own pages (the wizard,
 *   Settings with its tabs, Tasks, the Hub pairing, Upgrade) are on, nothing
 *   of a multi-user panel is, and the layout entries have the values every
 *   edition starts from.
 * - A demo panel offers no upgrade, no Hub pairing and no setup wizard; the
 *   rest of its map is the Community one.
 * - The owner's REST and MCP keys, with the switches that turn the panel's
 *   REST API and MCP on, are My Account's API tab (`account_api` `owner`),
 *   not a Settings tab, with the REST reference linked from it.
 * - Connect AI is always on in full for the Community panel's owner (One-click
 *   connect and the token's command choice), a demo panel's too; the owner's
 *   read of the API access is Community/ApiAccessTest's.
 * - An edition replaces the answer by binding the contract; `/home` sends
 *   whatever it answers.
 */
final class HomeCapabilitiesTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_community_panel_sends_the_community_map_to_a_user(): void
    {
        $this->assertInstanceOf(CommunityCapabilities::class, app(ClientAreaCapabilities::class));

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $this->actingAs(User::factory()->create())->getJson('/api/home')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/shared/session/session.api.ts:121 (new: `app.capabilities` replaces the edition checks that began with `app.community_panel`)
            ->assertJsonPath('app.capabilities', [
                'setup_wizard' => true,
                'settings' => ['general', 'backups', 'ai-console'],
                'tasks_page' => true,
                'upgrade' => true,
                'hub_pairing' => true,
                'connect_ai' => ['oauth' => true, 'commands' => true],
                'account_api' => 'owner',
                'api_reference' => true,
                'dark_mode_switch' => true,
                'admin_area' => false,
                'admin_managed' => false,
                'sso_login' => false,
                'reseller_area' => false,
                'help' => 'community',
                'services_page' => false,
                'service_limits' => false,
                'open_project' => true,
                'admin_sso' => 'dialog',
                'preview' => true,
                'drag_drop_deploy' => true,
                'server_metrics' => true,
                'hosting_sections' => ['file-manager', 'domains', 'ftp', 'sftp', 'databases', 'cron', 'containers'],
                'ssl_live_updates' => true,
                'loading_speed' => true,
                'backups' => ['plan_limits' => false, 'store_setup' => true],
                'project_monitoring' => false,
            ]);
    }

    public function test_a_guest_gets_every_capability_too(): void
    {
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $response = $this->getJson('/api/home')->assertOk();

        // CA reads: src/frontend/client-area/src/shared/session/session.api.ts:119 (new: the guards read `app.capabilities` before sign-in)
        $this->assertSame(Capability::ALL, array_keys($response->json('app.capabilities')));
        $this->assertSame(Capability::ALL, array_keys(Capability::community()));
    }

    public function test_a_demo_panel_offers_no_upgrade_hub_pairing_or_setup_wizard(): void
    {
        config(['client-area.demo_mode' => true]);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $capabilities = $this->actingAs(User::factory()->create())->getJson('/api/home')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/shared/session/session.api.ts:119 (new: the menu's Upgrade item and the Hub reminder follow `app.capabilities`)
            ->assertJsonPath('app.demo_mode', true)
            ->json('app.capabilities');

        $this->assertSame([
            ...Capability::community(),
            'setup_wizard' => false,
            'upgrade' => false,
            'hub_pairing' => false,
        ], $capabilities);

        // A guest of the demo (the sign-in page) gets the same answer.
        $guest = $this->app->make(ClientAreaCapabilities::class)->capabilities(null, []);
        $this->assertSame([false, false, false], [$guest['setup_wizard'], $guest['upgrade'], $guest['hub_pairing']]);
    }

    public function test_without_demo_mode_the_wizard_and_the_hub_pairing_are_offered(): void
    {
        config(['client-area.demo_mode' => false]);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $this->actingAs(User::factory()->create())->getJson('/api/home')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/app/router/setup-guard.ts:37 (new: the wizard steps follow `app.capabilities.setup_wizard`)
            ->assertJsonPath('app.capabilities.setup_wizard', true)
            ->assertJsonPath('app.capabilities.hub_pairing', true)
            ->assertJsonPath('app.capabilities.upgrade', true);
    }

    public function test_connect_ai_is_always_on_in_full_for_the_community_owner(): void
    {
        $user = User::factory()->create();

        foreach ([false, true] as $demo) {
            config(['client-area.demo_mode' => $demo]);

            // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
            $this->actingAs($user)->getJson('/api/home')
                ->assertOk()
                // CA reads: src/frontend/client-area/src/app/router/setup-guard.ts:41 (new: the page's One-click connect and the token's command choice follow `app.capabilities.connect_ai`)
                ->assertJsonPath('app.capabilities.connect_ai', ['oauth' => true, 'commands' => true]);
        }
    }

    public function test_the_owners_api_keys_are_a_tab_of_my_account_not_of_settings(): void
    {
        foreach ([false, true] as $demo) {
            config(['client-area.demo_mode' => $demo]);

            // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
            $capabilities = $this->actingAs(User::factory()->create())->getJson('/api/home')
                ->assertOk()
                ->json('app.capabilities');

            $this->assertIsArray($capabilities);
            $this->assertSame(Capability::ACCOUNT_API_OWNER, $capabilities[Capability::ACCOUNT_API] ?? null);
            $this->assertTrue($capabilities[Capability::API_REFERENCE] ?? null);
            $settings = $capabilities[Capability::SETTINGS] ?? null;
            $this->assertIsArray($settings);
            $this->assertNotContains('api', $settings);
        }
    }

    public function test_home_sends_what_the_bound_edition_answers(): void
    {
        $this->app->instance(ClientAreaCapabilities::class, new class implements ClientAreaCapabilities
        {
            public function capabilities(?PanelUser $user, array $app): array
            {
                return [
                    ...Capability::community(),
                    Capability::SETTINGS => [],
                    Capability::TASKS_PAGE => false,
                    Capability::ADMIN_AREA => $user !== null,
                    Capability::SERVICES_PAGE => $app['billing_enabled'] ?? null,
                ];
            }
        });

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $this->getJson('/api/home')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/app/router/setup-guard.ts:38 (new: `app.capabilities`)
            ->assertJsonPath('app.capabilities.settings', [])
            ->assertJsonPath('app.capabilities.admin_area', false)
            // A guest's `app` block has no billing flag.
            ->assertJsonPath('app.capabilities.services_page', null);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $this->actingAs(User::factory()->create())->getJson('/api/home')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/app/router/setup-guard.ts:39 (new: the menu follows `app.capabilities`)
            ->assertJsonPath('app.capabilities.tasks_page', false)
            ->assertJsonPath('app.capabilities.admin_area', true)
            ->assertJsonPath('app.capabilities.services_page', false);
    }
}
