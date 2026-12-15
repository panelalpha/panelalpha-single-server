<?php

namespace Tests\Unit\Packages\EngineClient;

use PanelAlpha\EngineClient\EngineWriteGuard;
use PanelAlpha\EngineClient\Exceptions\EngineWriteRefusedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * {@see EngineWriteGuard}: while the Engines may only be read, every request
 * that would change one is refused and every read goes through; switched
 * off (or never bound) it refuses nothing.
 */
final class EngineWriteGuardTest extends TestCase
{
    /**
     * @return array<string, array{string, string, 2?: array<string, mixed>}>
     */
    public static function reads(): array
    {
        return [
            'a project' => ['GET', 'projects/alice'],
            'the WordPress plugins' => ['GET', 'projects/alice/wp/plugins?fields=name'],
            'a file download' => ['GET', 'projects/alice/files/download'],
            'the deploy key, which reading never makes' => ['GET', 'projects/alice/git/deploy-key'],
            'a HEAD' => ['HEAD', 'projects/alice'],
            'a git source inspection' => ['POST', 'source/inspect'],
            'the branches of a git source' => ['POST', 'source/refs'],
            'a Lighthouse report' => ['POST', 'lighthouse/generate-report'],
            'a backup storage test' => ['POST', 'backup-containers/3/test'],
            'a WordPress import source test' => ['POST', 'wordpress/migrations/test'],
            'a certificate request\'s plan' => ['POST', 'projects/alice/domains/shop.example.com/request-ssl-cert', ['dry_run' => true]],
        ];
    }

    /**
     * @return array<string, array{string, string, 2?: array<string, mixed>}>
     */
    public static function writes(): array
    {
        return [
            'a new project' => ['POST', 'projects'],
            'a project update' => ['PUT', 'projects/alice'],
            'a project delete' => ['DELETE', 'projects/alice'],
            'a WP-CLI command, read or not' => ['POST', 'projects/alice/wp/command', ['args' => ['plugin', 'list']]],
            'an SSH command' => ['POST', 'projects/alice/ssh/command'],
            'a WordPress SSO token' => ['POST', 'projects/alice/wp/users/admin/sso'],
            'an app user SSO token' => ['POST', 'projects/alice/app/users/1/sso'],
            'a phpMyAdmin SSO token' => ['POST', 'projects/alice/mysql/phpmyadmin-sso-token'],
            'a certificate request' => ['POST', 'projects/alice/domains/shop.example.com/request-ssl-cert'],
            'a certificate request with a false dry run' => ['POST', 'projects/alice/domains/shop.example.com/request-ssl-cert', ['dry_run' => false]],
            'a dry run on another path' => ['POST', 'projects/alice/wp/search-replace', ['dry_run' => true]],
            'a source inspection under a project' => ['POST', 'projects/alice/source/inspect'],
            'a firewall rule' => ['POST', 'firewall/rules'],
            'an Engine update' => ['PUT', 'system/update'],
            'a test e-mail' => ['POST', 'system/exim-send-test-email'],
            'an upload' => ['POST', 'projects/alice/files/upload'],
            'a PATCH' => ['PATCH', 'projects/alice'],
            'a task cancel' => ['POST', 'tasks/12/cancel'],
            'a WordPress import' => ['POST', 'wordpress/migrations'],
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     */
    #[DataProvider('reads')]
    public function test_a_read_goes_through_a_read_only_guard(string $method, string $path, array $body = []): void
    {
        $this->assertFalse(EngineWriteGuard::changes($method, $path, $body));
        (new EngineWriteGuard(static fn (): bool => true))->check($method, $path, $body);
        $this->addToAssertionCount(1);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    #[DataProvider('writes')]
    public function test_a_change_is_refused_by_a_read_only_guard(string $method, string $path, array $body = []): void
    {
        $this->assertTrue(EngineWriteGuard::changes($method, $path, $body));

        try {
            (new EngineWriteGuard(static fn (): bool => true))->check($method, $path, $body);
            $this->fail('The change was let through.');
        } catch (EngineWriteRefusedException $e) {
            $this->assertSame(strtoupper($method), $e->method);
            $this->assertSame($path, $e->path);
        }
    }

    /**
     * @param  array<string, mixed>  $body
     */
    #[DataProvider('writes')]
    public function test_a_guard_that_is_off_refuses_nothing(string $method, string $path, array $body = []): void
    {
        (new EngineWriteGuard)->check($method, $path, $body);
        (new EngineWriteGuard(static fn (): bool => false))->check($method, $path, $body);
        $this->assertFalse((new EngineWriteGuard)->isReadOnly());
    }

    public function test_the_engine_mcp_server_is_listed_but_no_tool_is_called(): void
    {
        $guard = new EngineWriteGuard(static fn (): bool => true);
        $url = 'https://engine.example.com/mcp';

        $guard->checkMcp('POST', $url, '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{}}');
        $guard->checkMcp('POST', $url, '{"jsonrpc":"2.0","method":"notifications/initialized"}');
        $guard->checkMcp('POST', $url, '[{"jsonrpc":"2.0","id":1,"method":"tools/list"},{"jsonrpc":"2.0","id":2,"method":"ping"}]');
        $guard->checkMcp('GET', $url, null);

        foreach ([
            '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"project_list"}}',
            '[{"jsonrpc":"2.0","id":1,"method":"tools/list"},{"jsonrpc":"2.0","id":2,"method":"tools/call"}]',
            'not json',
            '[]',
            null,
        ] as $body) {
            try {
                $guard->checkMcp('POST', $url, $body);
                $this->fail('A tool call was let through.');
            } catch (EngineWriteRefusedException $e) {
                $this->assertSame('POST', $e->method);
            }
        }

        (new EngineWriteGuard)->checkMcp('POST', $url, '{"jsonrpc":"2.0","id":1,"method":"tools/call"}');
    }
}
