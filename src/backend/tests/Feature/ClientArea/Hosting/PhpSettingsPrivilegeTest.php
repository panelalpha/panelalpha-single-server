<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A project's PHP settings are read only with the privilege that changes them
 * (`hosting.manage_php_settings`), as every other hosting list is: the Client
 * Area shows the PHP settings card only behind it, and a view-only share,
 * which has no hosting privilege, read the site's php.ini values.
 */
class PhpSettingsPrivilegeTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function fakeSettings(): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
                ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'addon', 'details' => []],
            ]]),
            // Engine: core/app/Http/Controllers/DomainController.php:98 -> php-directives
            'engine.example.com/api/domains/site1.example.com/php-directives' => Http::response(['data' => ['memory_limit' => '111M']]),
            // Engine: core/app/Http/Controllers/User/PhpController.php:34 -> listCustomIniSettings
            'engine.example.com/api/projects/site1/php/custom-ini-settings*' => Http::response(['settings' => ['memory_limit' => '300M']]),
        ]);
    }

    private function assertNoSettingsRead(): void
    {
        Http::assertNotSent(static fn (HttpRequest $request): bool => str_contains($request->url(), '/php-directives')
            || str_contains($request->url(), '/custom-ini-settings'));
    }

    public function test_a_share_without_the_php_settings_privilege_reads_no_domain_php_settings(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $this->denyPrivilege('hosting.manage_php_settings');
        $this->fakeSettings();

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/developer-settings.api.ts:85
            ->getJson("/api/server-accounts/{$application->id}/domains/site1.example.com/php-settings")
            ->assertForbidden();

        $this->assertNoSettingsRead();
    }

    public function test_a_share_without_the_php_settings_privilege_reads_no_custom_php_ini_settings(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $this->denyPrivilege('hosting.manage_php_settings');
        $this->fakeSettings();

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/entities/api-access/api-access.api.ts:31 (the User API's `php_ini_get`; the Client Area has no call of its own)
            ->getJson("/api/projects/{$application->id}/php/custom-ini-settings?php_version=8.4")
            ->assertForbidden();

        $this->assertNoSettingsRead();
    }

    public function test_the_php_settings_privilege_alone_reads_both(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $this->denyPrivilege('hosting.manage_domains', 'hosting.change_php_version');
        $this->fakeSettings();

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/developer-settings.api.ts:85
            ->getJson("/api/server-accounts/{$application->id}/domains/site1.example.com/php-settings")
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/PhpSettingsCard.vue:89
            ->assertJsonPath('directives.0', ['directive' => 'memory_limit', 'value' => '111M']);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/entities/api-access/api-access.api.ts:31 (the User API's `php_ini_get`; the Client Area has no call of its own)
            ->getJson("/api/projects/{$application->id}/php/custom-ini-settings?php_version=8.4")
            ->assertOk();
    }
}
