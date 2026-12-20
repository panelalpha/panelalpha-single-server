<?php

namespace Tests\Feature\ClientArea\UserApi;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Collection;
use PanelAlpha\ClientArea\Access\Privileges;
use PanelAlpha\ClientArea\Contracts\AccessResolver;
use PanelAlpha\ClientArea\Contracts\PanelUser;
use PanelAlpha\ClientArea\Contracts\UserApiPolicy;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use PanelAlpha\ClientArea\UserApi\UserApiTokens;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Feature\ClientArea\EngineFixtures;

/**
 * An owner of one project who holds every privilege but one, and the panel's
 * MCP server called with their key: what a tool's privilege gate refuses.
 *
 * @mixin \Tests\TestCase
 */
trait WithheldPrivilegeFixtures
{
    use EngineFixtures;

    /**
     * A multi-user edition (the owner's projects linked, a resolver that
     * withholds one privilege): wrapping Community's single-user resolver
     * alone mixes single-user mode, which the MCP gate refuses with a
     * SingleUserModeException. A paid edition also binds its user API policy:
     * Community's default turns MCP off for everyone once the panel is not
     * single-user, so `/mcp` would answer 403 before the gate ran.
     *
     * @param  list<string>  $projects  the owner's projects by Engine username
     */
    protected function ownerWithout(User $owner, array $projects, string $privilege): void
    {
        $this->bindMultiUserEdition([$owner->id => $projects]);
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
     * An MCP key of the user; its plain text.
     */
    protected function mcpKey(User $user): string
    {
        return (string) app(UserApiTokens::class)->create($user, UserApiKind::MCP, 'Claude', null, null)['plain_text_token'];
    }

    /**
     * The result of one `tools/call` on `<panel>/mcp`.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    protected function toolCall(string $key, string $tool, array $arguments): array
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
    protected function toolText(array $result): string
    {
        return (string) ($result['content'][0]['text'] ?? '');
    }
}
