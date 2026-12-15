<?php

namespace Tests\Feature\ClientArea\UserApi;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Access\Privileges;
use PanelAlpha\ClientArea\Contracts\AccessResolver;
use PanelAlpha\ClientArea\Contracts\PanelUser;
use PanelAlpha\ClientArea\Contracts\UserApiPolicy;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use PanelAlpha\ClientArea\UserApi\UserApiTokens;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * `domain_php_directives_set` runs the Client Area's
 * `PUT …/domains/{domain}/php-settings`, so the MCP gate checks the privilege
 * that route needs (`hosting.manage_php_settings`), not the PHP version's.
 */
final class DomainPhpDirectivesToolPrivilegeTest extends TestCase
{
    use EngineFixtures;
    use RefreshDatabase;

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
        $this->ownerWithout('hosting.change_php_version');

        $result = $this->toolCall($this->key(), 'domain_php_directives_set', [
            'name' => 'site1',
            'domain' => 'site1.example.com',
            'settings' => [['directive' => 'memory_limit', 'value' => '128M']],
        ]);

        $this->assertNotSame(self::REFUSED, $this->text($result));
    }

    public function test_the_directives_write_is_refused_by_the_gate_without_the_php_settings_privilege(): void
    {
        $this->ownerWithout('hosting.manage_php_settings');

        $result = $this->toolCall($this->key(), 'domain_php_directives_set', [
            'name' => 'site1',
            'domain' => 'site1.example.com',
            'settings' => [['directive' => 'memory_limit', 'value' => '128M']],
        ]);

        $this->assertTrue($result['isError'] ?? false);
        $this->assertSame(self::REFUSED, $this->text($result));
        Http::assertNotSent(static fn (Request $request): bool => $request->method() === 'PUT');
    }

    /**
     * The owner holds every privilege but one. A multi-user edition (the
     * owner's project linked, a resolver that withholds one privilege): wrapping
     * Community's single-user resolver alone mixes single-user mode, which the
     * MCP gate refuses with a SingleUserModeException. A paid
     * edition also binds its user API policy: Community's default turns MCP
     * off for everyone once the panel is not single-user, so `/mcp` would answer
     * 403 before the gate ran.
     */
    private function ownerWithout(string $privilege): void
    {
        $this->bindMultiUserEdition([$this->owner->id => ['site1']]);
        $this->app->instance(UserApiPolicy::class, new class implements UserApiPolicy
        {
            public function enabled(PanelUser $user, string $kind): bool
            {
                return in_array($kind, UserApiKind::ALL, true);
            }

            public function refusal(PanelUser $user, string $kind): ?string
            {
                return null;
            }

            public function enabledForProject(PanelUser $user, Application $application, string $kind): bool
            {
                return true;
            }

            public function enabledForService(PanelUser $user, int $serviceId, string $kind): bool
            {
                return true;
            }

            public function active(PanelUser $user): bool
            {
                return true;
            }
        });
        $owner = $this->owner;

        $this->app->instance(AccessResolver::class, new class($privilege, $owner) implements AccessResolver
        {
            public function __construct(private readonly string $denied, private readonly User $owner) {}

            public function privileges(Authenticatable $user, Application $application): array
            {
                return array_values(array_diff(Privileges::ALL, [$this->denied]));
            }

            public function allows(Authenticatable $user, Application $application, string $privilege): bool
            {
                return $privilege !== $this->denied;
            }

            public function allowsUser(Authenticatable $user, string $privilege): bool
            {
                return $privilege !== $this->denied;
            }

            public function usersFor(Application $application): Collection
            {
                return collect([$this->owner]);
            }
        });
    }

    /**
     * An MCP key of the owner; its plain text.
     */
    private function key(): string
    {
        return (string) app(UserApiTokens::class)->create($this->owner, UserApiKind::MCP, 'Claude', null, null)['plain_text_token'];
    }

    /**
     * The result of one `tools/call` on `<panel>/mcp`.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function toolCall(string $key, string $tool, array $arguments): array
    {
        // CA: src/frontend/client-area/src/entities/api-access/api-access.api.ts:31 (new: an AI client calls the panel's MCP server with its key)
        $response = $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments]], [
            'Authorization' => 'Bearer '.$key,
            'Accept' => 'application/json, text/event-stream',
        ])->assertOk();
        $this->app['auth']->forgetGuards();
        $body = $response->baseResponse instanceof StreamedResponse ? $response->streamedContent() : (string) $response->getContent();
        $lines = array_values(array_filter(array_map(static fn (string $line): string => preg_replace('/^data: /', '', $line) ?? '', explode("\n", $body)), static fn (string $line): bool => str_starts_with($line, '{')));

        return (array) (json_decode((string) end($lines), true)['result'] ?? []);
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function text(array $result): string
    {
        return (string) ($result['content'][0]['text'] ?? '');
    }
}
