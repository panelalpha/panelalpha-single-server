<?php

namespace Tests\Feature;

use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * The user API is `<panel>/api/…`, the Client Area's own routes: the edge nginx must hand
 * it to the backend under `/api` like every other API path, and no location
 * ahead of `/api` may take it (the SPA's catch-all would answer index.html).
 */
class UserApiNginxRoutingTest extends TestCase
{
    public function test_the_client_area_server_routes_api_v1_to_the_backend(): void
    {
        $server = $this->serverBlock(80);

        $start = strpos($server, 'location /api {');
        $this->assertIsInt($start, 'Server 80 must have a `location /api` prefix.');
        $end = strpos($server, "\n        }\n", $start);
        $block = substr($server, $start, $end === false ? null : $end - $start);
        $this->assertStringContainsString('proxy_pass http://'.TestNetwork::LOOPBACK.':82/api;', $block, 'Server 80 must proxy the /api prefix, /api/v1 included, to the backend on port 82.');

        preg_match_all('#location\s+(=|\^~|~\*?)?\s*("[^"]+"|[^\s{]+)\s*\{#', $server, $locations, PREG_SET_ORDER);
        foreach ($locations as [, $modifier, $pattern]) {
            $pattern = trim($pattern, '"');
            if ($modifier === '~' || $modifier === '~*') {
                $this->assertSame(0, preg_match('#'.str_replace('#', '\\#', $pattern).'#', '/api/v1/projects/site1/domains'), "The regex location {$pattern} must not take /api/v1.");

                continue;
            }
            if ($pattern !== '/api' && $pattern !== '/') {
                $this->assertFalse(str_starts_with('/api/v1/projects', $pattern), "The location {$pattern} must not take /api/v1.");
            }
        }
    }

    /**
     * A path sent to /api that nginx normalises out of it
     * (`/api/projects/..%2f..%2fetc%2fpasswd` is `/etc/passwd`) is a JSON 404,
     * not the SPA's index.html with 200. The map's regex is PCRE, as nginx's.
     */
    public function test_a_path_normalised_out_of_api_is_a_json_404_not_the_spa(): void
    {
        $config = (string) file_get_contents(base_path('../config/nginx.conf'));
        $this->assertSame(1, preg_match('#map "\$request_uri \$uri" \$panelalpha_api_escaped \{\s*"~([^"]+)"\s+1;#', $config, $map), 'nginx.conf must map "$request_uri $uri" to $panelalpha_api_escaped.');
        $escaped = static fn (string $requestUri, string $uri): bool => preg_match('#'.str_replace('#', '\\#', $map[1]).'#', $requestUri.' '.$uri) === 1;

        foreach ([
            ['/api/projects/..%2f..%2fetc%2fpasswd', '/etc/passwd'],
            ['/api/projects/../../index.html', '/index.html'],
            ['/api/%2e%2e/admin/', '/admin/'],
        ] as [$requestUri, $uri]) {
            $this->assertTrue($escaped($requestUri, $uri), "{$requestUri} normalised to {$uri} must be refused.");
        }
        foreach ([
            ['/api/projects/729', '/api/projects/729'],
            ['/api/projects/a/../729', '/api/projects/729'],
            ['/api?x=1', '/api'],
            ['/projects', '/projects'],
            ['/apix', '/apix'],
            ['/', '/index.html'],
        ] as [$requestUri, $uri]) {
            $this->assertFalse($escaped($requestUri, $uri), "{$requestUri} as {$uri} must be served as before.");
        }

        foreach ([80] as $port) {
            $server = $this->serverBlock($port);
            $this->assertMatchesRegularExpression('#if \(\$panelalpha_api_escaped\) \{\s*rewrite \^ /__panelalpha_api_not_found last;\s*\}#', $server, "Server {$port} must send an escaped /api path to the JSON 404.");
            $this->assertMatchesRegularExpression('#location = /__panelalpha_api_not_found \{\s*internal;\s*default_type application/json;\s*return 404 \'\{"message":"Not found"\}\';#', $server, "Server {$port} must answer it as JSON.");
        }
    }

    private function serverBlock(int $port): string
    {
        foreach (explode('    server {', (string) file_get_contents(base_path('../config/nginx.conf'))) as $chunk) {
            if (str_contains($chunk, ':'.$port.' default_server;') || str_contains($chunk, 'listen '.$port.' default_server;')) {
                return $chunk;
            }
        }

        $this->fail("nginx.conf must define a server on port {$port}.");
    }
}
