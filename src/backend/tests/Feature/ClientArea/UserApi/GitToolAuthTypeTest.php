<?php

namespace Tests\Feature\ClientArea\UserApi;

use PanelAlpha\ClientArea\UserApi\Tools\GitConnectTool;
use PanelAlpha\ClientArea\UserApi\Tools\GitRepositoryTestTool;
use PanelAlpha\ClientArea\UserApi\Tools\GitUpdateCredentialsTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The git tools' schema names the Engine's only `auth_type`, `pat`
 * (Engine: core/app/Http/Requests/Git/GitConnectRequest.php:36 `nullable|in:pat`;
 * the panel reads `pat` as "a token comes with it", GitService::asksForToken()).
 */
final class GitToolAuthTypeTest extends TestCase
{
    /**
     * @return array<string, array{class-string}>
     */
    public static function tools(): array
    {
        return [
            'git_connect' => [GitConnectTool::class],
            'git_update_credentials' => [GitUpdateCredentialsTool::class],
            'git_repository_test' => [GitRepositoryTestTool::class],
        ];
    }

    /**
     * @param  class-string  $tool
     */
    #[DataProvider('tools')]
    public function test_auth_type_names_only_the_value_the_engine_takes(string $tool): void
    {
        /** @var array{inputSchema: array{properties: array<string, array<string, mixed>>}} $definition */
        $definition = $tool::definition();
        $authType = $definition['inputSchema']['properties']['auth_type'];

        $this->assertSame(['pat'], $authType['enum'] ?? null);
        $this->assertStringNotContainsString('`token`.', (string) $authType['description']);
    }
}
