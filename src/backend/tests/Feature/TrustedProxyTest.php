<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * The client IP cannot be spoofed: the host app trusts only the container nginx
 * (loopback) and only its forwarded headers, and the edge generates its
 * `set_real_ip_from` list from `TRUSTED_FRONT_PROXIES` (empty by default, so nginx
 * reads no client header). The real-image probe lives in
 * `backend/scripts/check-container-config.sh`.
 *
 * The real_ip rules belong to the front server alone: at the `http` level they would
 * also rewrite REMOTE_ADDR on the loopback backend hop, and Laravel would then ignore
 * X-Forwarded-Proto behind the Engine's TLS.
 *
 * @see src/config/nginx.conf
 * @see src/backend/scripts/write-trusted-proxies.sh
 * @see src/entrypoint.sh (trusted front proxies block)
 */
class TrustedProxyTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['sanctum.stateful' => []]);
    }

    public function test_the_panel_trusts_only_the_forwarded_for_and_proto_headers(): void
    {
        // Running one request lets TrustProxies write the header set the app
        // trusts; a default trustProxies() call would also accept
        // X-Forwarded-Host/Port/Prefix. The panel adds
        // X-Forwarded-Proto so the Engine proxy's https marks the cookie Secure.
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $this->getJson('/api/home')->assertOk();

        $this->assertSame(
            Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO,
            SymfonyRequest::getTrustedHeaderSet(),
            'the panel must trust X-Forwarded-For and X-Forwarded-Proto, not Host/Port/Prefix',
        );
    }

    public function test_a_rotating_forwarded_for_from_an_untrusted_peer_keeps_one_ip_bucket(): void
    {
        $this->configureEngine();
        // Engine: core/app/Http/Controllers/SystemController.php:51 -> info() mcp_url
        // Engine: core/app/Http/Controllers/McpTokenController.php:161 -> check()
        Http::fake([
            'engine.example.com/api/system/info' => Http::response(['data' => ['mcp_url' => 'https://engine.example.com/mcp']]),
            'engine.example.com/mcp/check' => Http::response(['valid' => true]),
        ]);

        // The request arrives directly from a public client, not from the
        // container nginx, so its X-Forwarded-For must be ignored: every request
        // shares the peer-IP bucket and the 61st is 429. With
        // `trustProxies(at: '*')` each header would open a new bucket.
        $this->withServerVariables(['REMOTE_ADDR' => TestNetwork::public(7)]);
        // Every bearer is a token the panel minted (the `/mcp`
        // gatekeeper refuses anything else), so each request reaches the Engine
        // and only the shared IP bucket can stop the 61st.
        $user = User::factory()->create();
        $bearers = array_map(fn (int $id): string => $this->ownedMcpBearer($id, $user), range(1, 61));

        for ($i = 0; $i < 60; $i++) {
            $this->getJson('/mcp/check', [
                'Authorization' => 'Bearer '.$bearers[$i],
                'X-Forwarded-For' => '198.51.100.'.$i,
            ])->assertOk();
        }

        $this->getJson('/mcp/check', [
            'Authorization' => 'Bearer '.$bearers[60],
            'X-Forwarded-For' => TestNetwork::public2(250),
        ])->assertStatus(429);
    }

    /**
     * What the container nginx sends the backend for a visitor of an https
     * panel through the Engine's TLS front: the peer is its own loopback, the
     * visitor's address is the X-Forwarded-For it wrote, the scheme the
     * X-Forwarded-Proto it passed on.
     */
    public function test_an_https_request_through_the_container_nginx_is_secure_with_https_links_and_the_visitors_ip(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => TestNetwork::LOOPBACK]);
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $this->getJson('/api/home', [
            'X-Forwarded-For' => TestNetwork::public(9),
            'X-Forwarded-Proto' => 'https',
        ])->assertOk();

        // The request the app handled, and the links it builds from it.
        $request = $this->app->make('request');
        $this->assertInstanceOf(Request::class, $request);
        $this->assertTrue($request->isSecure(), 'a trusted https must make the request secure');
        $this->assertSame('https://localhost/connect-ai', url('/connect-ai'));
        $this->assertSame('https://localhost/connect-ai', secure_url('/connect-ai'));
        $this->assertStringStartsWith('https://localhost/', route('mcp.oauth.protected-resource.nested', ['path' => 'mcp']));
        $this->assertSame(TestNetwork::public(9), $request->ip(), 'the visitor is the address nginx wrote, not the loopback');
    }

    public function test_a_spoofed_forwarded_for_through_the_container_nginx_keeps_the_visitors_ip_bucket(): void
    {
        $this->configureEngine();
        // Engine: core/app/Http/Controllers/SystemController.php:51 -> info() mcp_url
        // Engine: core/app/Http/Controllers/McpTokenController.php:161 -> check()
        Http::fake([
            'engine.example.com/api/system/info' => Http::response(['data' => ['mcp_url' => 'https://engine.example.com/mcp']]),
            'engine.example.com/mcp/check' => Http::response(['valid' => true]),
        ]);

        // Through the container nginx: the peer is its loopback. nginx writes
        // the visitor's address itself; if a client's own entries ever reached
        // the app in front of it, Laravel takes the right-most untrusted one,
        // the visitor's, so rotating them opens no new bucket and the 61st
        // request is 429.
        $this->withServerVariables(['REMOTE_ADDR' => TestNetwork::LOOPBACK]);
        $user = User::factory()->create();
        $bearers = array_map(fn (int $id): string => $this->ownedMcpBearer($id, $user), range(1, 61));

        for ($i = 0; $i < 60; $i++) {
            $this->getJson('/mcp/check', [
                'Authorization' => 'Bearer '.$bearers[$i],
                'X-Forwarded-For' => '198.51.100.'.$i.', '.TestNetwork::public(7),
                'X-Forwarded-Proto' => 'https',
            ])->assertOk();
        }

        $this->getJson('/mcp/check', [
            'Authorization' => 'Bearer '.$bearers[60],
            'X-Forwarded-For' => TestNetwork::public2(250).', '.TestNetwork::public(7),
            'X-Forwarded-Proto' => 'https',
        ])->assertStatus(429);
    }

    public function test_the_real_ip_rules_are_the_front_servers_alone(): void
    {
        $nginx = (string) file_get_contents(base_path('../config/nginx.conf'));
        $include = 'include /etc/nginx/snippets/panelalpha-real-ip*.conf;';

        $front = $this->serverBlock($nginx, 'listen 80 default_server;');
        $backend = $this->serverBlock($nginx, 'listen '.TestNetwork::LOOPBACK.':82 default_server;');
        $this->assertSame(1, substr_count($nginx, $include), 'the real_ip rules are included once');
        $this->assertStringContainsString($include, $front, 'the front server reads the trusted front proxies');
        $this->assertStringNotContainsString('panelalpha-real-ip', $backend, 'the backend hop must keep the loopback peer');
        $this->assertStringNotContainsString('real_ip', $backend);

        // The generated rules never land in the `http` level's conf.d include.
        $run = $this->runProxiesScript(TestNetwork::LOOPBACK.'/32,'.TestNetwork::DOCKER_BRIDGE_CIDR);
        $this->assertDirectoryDoesNotExist($run['root'].'/etc/nginx/conf.d');
        $this->assertStringContainsString('set_real_ip_from '.TestNetwork::LOOPBACK.'/32;', (string) file_get_contents($run['root'].'/etc/nginx/snippets/panelalpha-real-ip.conf'));
    }

    public function test_the_http_level_fragment_of_an_earlier_start_is_removed(): void
    {
        $root = sys_get_temp_dir().'/panelalpha-proxies-'.bin2hex(random_bytes(6));
        mkdir($root.'/etc/nginx/conf.d', 0777, true);
        file_put_contents($root.'/etc/nginx/conf.d/01-panelalpha-real-ip.conf', 'set_real_ip_from '.TestNetwork::LOOPBACK."/32;\n");

        foreach (['', TestNetwork::DOCKER_BRIDGE_CIDR] as $proxies) {
            $process = proc_open(['bash', base_path('scripts/write-trusted-proxies.sh'), $root], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['TRUSTED_FRONT_PROXIES' => $proxies, 'PATH' => (string) getenv('PATH')]);
            $this->assertIsResource($process);
            stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            $this->assertSame(0, proc_close($process));
            $this->assertFileDoesNotExist($root.'/etc/nginx/conf.d/01-panelalpha-real-ip.conf');
            file_put_contents($root.'/etc/nginx/conf.d/01-panelalpha-real-ip.conf', 'set_real_ip_from '.TestNetwork::LOOPBACK."/32;\n");
        }
    }

    /**
     * Every location of the front server that passes a request to the
     * backend writes X-Forwarded-For itself (a client's own header never
     * reaches the app) and passes the trusted scheme, in nginx.conf and in
     * the generated long-call locations.
     */
    public function test_every_way_to_the_backend_writes_the_visitors_address_and_scheme(): void
    {
        $nginx = (string) file_get_contents(base_path('../config/nginx.conf'));
        $root = sys_get_temp_dir().'/panelalpha-long-'.bin2hex(random_bytes(6));
        mkdir($root, 0777, true);
        $process = proc_open(['bash', base_path('scripts/write-long-call-timeouts.sh'), $root], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['PATH' => (string) getenv('PATH')]);
        $this->assertIsResource($process);
        stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        $this->assertSame(0, proc_close($process), $stderr);
        $long = (string) file_get_contents($root.'/etc/nginx/snippets/panelalpha-long-call.conf');

        // A location ends at the closing brace of its own indent (an `if` inside it has a deeper one).
        $backend = preg_quote(TestNetwork::LOOPBACK, '#').':82[;/]';
        $locations = [];
        foreach ([[$nginx, '        '], [$long, '']] as [$config, $indent]) {
            preg_match_all('#\n'.$indent.'location [^\n]*\{\n(?:(?!\n'.$indent.'\}).)*?proxy_pass http://'.$backend.'#s', "\n".$config, $found);
            $this->assertSame(substr_count($config, 'proxy_pass http://'.TestNetwork::LOOPBACK.':82'), count($found[0]), 'every proxy to the backend is a location of its own');
            $locations = [...$locations, ...$found[0]];
        }

        $this->assertGreaterThanOrEqual(14, count($locations));
        foreach ($locations as $location) {
            $name = (string) strtok(trim($location), "\n");
            $this->assertStringContainsString('proxy_set_header X-Forwarded-For $remote_addr;', $location, $name);
            $this->assertMatchesRegularExpression('#proxy_set_header X-Forwarded-Proto \$panelalpha_(front|forwarded)_proto;#', $location, $name);
        }
    }

    private function serverBlock(string $nginx, string $listen): string
    {
        $start = strpos($nginx, $listen);
        $this->assertNotFalse($start, $listen);
        $open = strrpos(substr($nginx, 0, $start), 'server {');
        $this->assertNotFalse($open);
        $depth = 0;
        for ($i = $open, $n = strlen($nginx); $i < $n; $i++) {
            if ($nginx[$i] === '{') {
                $depth++;
            } elseif ($nginx[$i] === '}' && --$depth === 0) {
                return substr($nginx, $open, $i - $open + 1);
            }
        }
        $this->fail('unclosed server block');
    }

    public function test_the_real_ip_fragment_is_absent_without_trusted_front_proxies(): void
    {
        $root = $this->runEntrypointBlock('');

        $this->assertFileDoesNotExist($root.'/etc/nginx/snippets/panelalpha-real-ip.conf');

        // The static config may not hard-code a trust range either: with the env
        // empty `$remote_addr` must stay the TCP peer.
        $nginx = (string) file_get_contents(base_path('../config/nginx.conf'));
        $this->assertStringNotContainsString('set_real_ip_from', $nginx);
        $this->assertStringNotContainsString('real_ip_header', $nginx);
    }

    public function test_the_real_ip_fragment_is_removed_when_the_list_is_emptied(): void
    {
        // A container that trusted a proxy on an earlier start must not keep
        // trusting it once TRUSTED_FRONT_PROXIES is cleared: the empty branch
        // deletes the fragment written by the previous run, so a downgrade is
        // not silently ignored.
        $root = $this->runEntrypointBlock('', seedExistingFragment: true);

        $this->assertFileDoesNotExist($root.'/etc/nginx/snippets/panelalpha-real-ip.conf');
    }

    public function test_the_real_ip_fragment_lists_the_configured_front_proxies(): void
    {
        $root = $this->runEntrypointBlock(TestNetwork::DOCKER_BRIDGE_CIDR.', '.TestNetwork::PRIVATE_10_CIDR);

        $fragment = (string) file_get_contents($root.'/etc/nginx/snippets/panelalpha-real-ip.conf');
        $this->assertStringContainsString('set_real_ip_from '.TestNetwork::DOCKER_BRIDGE_CIDR.';', $fragment);
        // Whitespace around a comma is allowed in the env value.
        $this->assertStringContainsString('set_real_ip_from '.TestNetwork::PRIVATE_10_CIDR.';', $fragment);
        $this->assertStringContainsString('real_ip_header X-Forwarded-For;', $fragment);
        // Only the right-most entry – the one the trusted hop appended. The
        // Engine's proxies append (`$proxy_add_x_forwarded_for`); with
        // recursive on, a client whose own address is private (so trusted)
        // would make nginx walk on into an address it prepended itself.
        $this->assertStringContainsString('real_ip_recursive off;', $fragment);
        $this->assertStringNotContainsString('real_ip_recursive on;', $fragment);
    }

    public function test_an_invalid_trusted_proxy_entry_is_refused(): void
    {
        // An entry is written straight into an nginx directive, so
        // a `;` or an `include` must never reach the generated file. The script
        // prints a [bootstrap] error, writes no fragment and still exits 0 so the
        // container start does not abort.
        $run = $this->runProxiesScript(TestNetwork::routable(4).'; include /etc/nginx/nginx.conf');

        $this->assertSame(0, $run['code']);
        $this->assertStringContainsString('[bootstrap]', $run['stderr']);
        $this->assertFileDoesNotExist($run['root'].'/etc/nginx/snippets/panelalpha-real-ip.conf');
    }

    #[DataProvider('catchAllProvider')]
    public function test_a_catch_all_trusted_proxy_entry_is_refused(string $entry): void
    {
        // `ANY_CIDR` / `::/0` would trust every client, so a `/0` prefix is
        // never written.
        $run = $this->runProxiesScript($entry);

        $this->assertSame(0, $run['code']);
        $this->assertStringContainsString('[bootstrap]', $run['stderr']);
        $this->assertFileDoesNotExist($run['root'].'/etc/nginx/snippets/panelalpha-real-ip.conf');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function catchAllProvider(): array
    {
        return [
            'IPv4' => [TestNetwork::ANY_CIDR],
            'IPv6' => ['::/0'],
        ];
    }

    public function test_a_mixed_valid_and_invalid_list_trusts_nobody(): void
    {
        // A single bad entry must not leave a subset of the
        // intended proxies trusted - the whole list is dropped (fail closed).
        $run = $this->runProxiesScript(TestNetwork::DOCKER_BRIDGE_CIDR.','.TestNetwork::ANY_CIDR);

        $this->assertSame(0, $run['code']);
        $this->assertStringContainsString('[bootstrap]', $run['stderr']);
        $this->assertFileDoesNotExist($run['root'].'/etc/nginx/snippets/panelalpha-real-ip.conf');
    }

    public function test_an_ipv6_cidr_entry_is_accepted(): void
    {
        // A valid IPv6 CIDR is a front proxy like any other.
        $run = $this->runProxiesScript('2001:db8::/32');

        $this->assertSame(0, $run['code']);
        $fragment = (string) file_get_contents($run['root'].'/etc/nginx/snippets/panelalpha-real-ip.conf');
        $this->assertStringContainsString('set_real_ip_from 2001:db8::/32;', $fragment);
    }

    #[DataProvider('malformedAddressProvider')]
    public function test_a_malformed_address_is_refused(string $entry): void
    {
        // Only a real IPv4/IPv6 address or CIDR may reach
        // nginx. `1::2::3` (two abbreviations) and `:::1` (three consecutive
        // colons) are not valid IPv6 and would make `nginx -t` fail, because
        // `set_real_ip_from` parses with ngx_parse_addr. They are rejected like
        // any other malformed entry, so the whole list stays untrusted.
        $run = $this->runProxiesScript($entry);

        $this->assertSame(0, $run['code']);
        $this->assertStringContainsString('[bootstrap]', $run['stderr']);
        $this->assertFileDoesNotExist($run['root'].'/etc/nginx/snippets/panelalpha-real-ip.conf');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function malformedAddressProvider(): array
    {
        return [
            'two abbreviations' => ['1::2::3'],
            'three leading colons' => [':::1'],
            'three middle colons' => ['1:::2'],
            'nine groups' => ['1:2:3:4:5:6:7:8:9'],
            'group too long' => ['12345::'],
        ];
    }

    public function test_the_trusted_front_proxies_fall_back_to_the_env_file(): void
    {
        // When TRUSTED_FRONT_PROXIES is empty, entrypoint.sh takes
        // it from the .env file; TRUSTED_PROXY_ENV makes that path testable.
        $env = $this->tempEnvFile("TRUSTED_FRONT_PROXIES=".TestNetwork::DOCKER_BRIDGE_CIDR."\n");
        try {
            $root = $this->runEntrypointBlock('', false, ['TRUSTED_PROXY_ENV' => $env]);
            $fragment = (string) file_get_contents($root.'/etc/nginx/snippets/panelalpha-real-ip.conf');
            $this->assertStringContainsString('set_real_ip_from '.TestNetwork::DOCKER_BRIDGE_CIDR.';', $fragment);
        } finally {
            unlink($env);
        }
    }

    public function test_a_quoted_env_file_value_is_unquoted(): void
    {
        // A value an operator wrote as "PRIVATE_10_CIDR" must arrive at
        // the validator without the quotes.
        $env = $this->tempEnvFile("TRUSTED_FRONT_PROXIES=\"".TestNetwork::PRIVATE_10_CIDR."\"\n");
        try {
            $root = $this->runEntrypointBlock('', false, ['TRUSTED_PROXY_ENV' => $env]);
            $fragment = (string) file_get_contents($root.'/etc/nginx/snippets/panelalpha-real-ip.conf');
            $this->assertStringContainsString('set_real_ip_from '.TestNetwork::PRIVATE_10_CIDR.';', $fragment);
        } finally {
            unlink($env);
        }
    }

    public function test_the_last_env_file_line_wins(): void
    {
        // The last TRUSTED_FRONT_PROXIES line is the effective one.
        $env = $this->tempEnvFile("TRUSTED_FRONT_PROXIES=".TestNetwork::DOCKER_BRIDGE_CIDR."\nTRUSTED_FRONT_PROXIES=".TestNetwork::PRIVATE_10_CIDR."\n");
        try {
            $root = $this->runEntrypointBlock('', false, ['TRUSTED_PROXY_ENV' => $env]);
            $fragment = (string) file_get_contents($root.'/etc/nginx/snippets/panelalpha-real-ip.conf');
            $this->assertStringContainsString('set_real_ip_from '.TestNetwork::PRIVATE_10_CIDR.';', $fragment);
            $this->assertStringNotContainsString(TestNetwork::DOCKER_BRIDGE_CIDR, $fragment);
        } finally {
            unlink($env);
        }
    }

    public function test_the_environment_takes_precedence_over_the_env_file(): void
    {
        // An explicit env var wins over the .env file.
        $env = $this->tempEnvFile("TRUSTED_FRONT_PROXIES=".TestNetwork::PRIVATE_10_CIDR."\n");
        try {
            $root = $this->runEntrypointBlock(TestNetwork::DOCKER_BRIDGE_CIDR, false, ['TRUSTED_PROXY_ENV' => $env]);
            $fragment = (string) file_get_contents($root.'/etc/nginx/snippets/panelalpha-real-ip.conf');
            $this->assertStringContainsString('set_real_ip_from '.TestNetwork::DOCKER_BRIDGE_CIDR.';', $fragment);
            $this->assertStringNotContainsString(TestNetwork::PRIVATE_10_CIDR, $fragment);
        } finally {
            unlink($env);
        }
    }

    /**
     * write-trusted-proxies.sh run directly against a temp root, so its
     * validation is tested at its own boundary.
     *
     * @return array{root: string, stdout: string, stderr: string, code: int}
     */
    private function runProxiesScript(string $proxies): array
    {
        $root = sys_get_temp_dir().'/panelalpha-proxies-'.bin2hex(random_bytes(6));
        mkdir($root, 0777, true);

        $inherited = getenv();
        $pipes = [];
        $process = proc_open(
            ['bash', base_path('scripts/write-trusted-proxies.sh'), $root],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            array_merge(is_array($inherited) ? $inherited : [], ['TRUSTED_FRONT_PROXIES' => $proxies]),
        );
        $this->assertIsResource($process);

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['root' => $root, 'stdout' => $stdout, 'stderr' => $stderr, 'code' => proc_close($process)];
    }

    private function tempEnvFile(string $contents): string
    {
        $path = sys_get_temp_dir().'/panelalpha-env-'.bin2hex(random_bytes(6));
        file_put_contents($path, $contents);

        return $path;
    }

    /**
     * The trusted-proxy block of entrypoint.sh, runnable on its own.
     */
    private function entrypointBlock(): string
    {
        $script = (string) file_get_contents(base_path('../entrypoint.sh'));
        $this->assertSame(
            1,
            preg_match('/# --- trusted front proxies: start ---(.*?)# --- trusted front proxies: end ---/s', $script, $matches),
            'entrypoint.sh must keep the trusted-proxy markers for this test',
        );

        return $matches[1];
    }

    /**
     * @param  array<string, string>  $extraEnv  overrides (e.g. TRUSTED_PROXY_ENV)
     * @return string the temp root
     */
    private function runEntrypointBlock(string $proxies, bool $seedExistingFragment = false, array $extraEnv = []): string
    {
        $root = sys_get_temp_dir().'/panelalpha-trusted-'.bin2hex(random_bytes(6));
        mkdir($root, 0777, true);

        if ($seedExistingFragment) {
            mkdir($root.'/etc/nginx/snippets', 0777, true);
            file_put_contents(
                $root.'/etc/nginx/snippets/panelalpha-real-ip.conf',
                "set_real_ip_from ".TestNetwork::PRIVATE_172_CIDR.";\nreal_ip_header X-Forwarded-For;\n",
            );
        }

        $fragment = $root.'/fragment.sh';
        file_put_contents($fragment, "#!/bin/bash\nset -e\n".$this->entrypointBlock());

        $inherited = getenv();
        $pipes = [];
        $environment = array_merge(is_array($inherited) ? $inherited : [], [
            'TRUSTED_PROXY_ROOT' => $root,
            'TRUSTED_PROXY_SCRIPT' => base_path('scripts/write-trusted-proxies.sh'),
            'TRUSTED_FRONT_PROXIES' => $proxies,
        ], $extraEnv);

        $process = proc_open(['bash', $fragment], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
        $this->assertIsResource($process);

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), $stdout.$stderr);

        return $root;
    }
}
