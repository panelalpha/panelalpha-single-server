<?php

namespace Tests\Feature\ClientArea\UserApi;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use Tests\TestCase;

/**
 * `domain_php_directives_set` runs the Client Area's
 * `PUT …/domains/{domain}/php-settings`, so the MCP gate checks the privilege
 * that route needs (`hosting.manage_php_settings`), not the PHP version's.
 */
final class DomainPhpDirectivesToolPrivilegeTest extends TestCase
{
    use RefreshDatabase;
    use WithheldPrivilegeFixtures;

    private const string REFUSED = 'Your access to this project does not allow domain_php_directives_set.';

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['sanctum.stateful' => []]);
        $this->configureEngine();
        $this->owner = User::factory()->create();
        Application::query()->create(['engine_id' => 1, 'engine_username' => 'site1', 'status' => 'active']);
        // Whatever the route reads or writes on the Engine answers empty: these tests pin the gate only.
        // Engine: core/app/Http/Controllers/DomainController.php:128 -> setPhpDirectives
        Http::fake(['*' => Http::response(['data' => []])]);
    }

    public function test_the_directives_write_passes_the_gate_without_the_php_version_privilege(): void
    {
        $this->ownerWithout($this->owner, ['site1'], 'hosting.change_php_version');

        $result = $this->toolCall($this->mcpKey($this->owner), 'domain_php_directives_set', [
            'name' => 'site1',
            'domain' => 'site1.example.com',
            'settings' => [['directive' => 'memory_limit', 'value' => '128M']],
        ]);

        $this->assertNotSame(self::REFUSED, $this->toolText($result));
    }

    public function test_the_directives_write_is_refused_by_the_gate_without_the_php_settings_privilege(): void
    {
        $this->ownerWithout($this->owner, ['site1'], 'hosting.manage_php_settings');

        $result = $this->toolCall($this->mcpKey($this->owner), 'domain_php_directives_set', [
            'name' => 'site1',
            'domain' => 'site1.example.com',
            'settings' => [['directive' => 'memory_limit', 'value' => '128M']],
        ]);

        $this->assertTrue($result['isError'] ?? false);
        $this->assertSame(self::REFUSED, $this->toolText($result));
        Http::assertNotSent(static fn (Request $request): bool => $request->method() === 'PUT');
    }
}
