<?php

namespace Tests\Feature;

use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * A request that outlives the gateway timeout gets the API's JSON, not nginx's
 * HTML "504 Gateway Time-out" page: both servers of the panel image (the front
 * on :80 and the backend on :82) answer their own 502/504 as `{message}` JSON;
 * an upstream 502/504 keeps its own body (no `proxy_intercept_errors`).
 *
 * The PHP test image has no nginx: this class pins the wiring.
 *
 * @see src/config/nginx.conf
 */
final class NginxGatewayJsonTest extends TestCase
{
    private const string MESSAGE = '{"message":"The server did not answer in time. Please try again in a moment."}';

    /** @return array{0: string, 1: string} the front server and the backend server */
    private function servers(): array
    {
        $nginx = (string) file_get_contents(base_path('../config/nginx.conf'));
        $backendAt = (int) strpos($nginx, 'listen '.TestNetwork::LOOPBACK.':82 default_server;');
        $this->assertGreaterThan(0, $backendAt);

        return [substr($nginx, 0, $backendAt), substr($nginx, $backendAt)];
    }

    public function test_both_servers_answer_their_own_gateway_errors_as_json(): void
    {
        foreach ($this->servers() as $server) {
            foreach ([502, 504] as $status) {
                $this->assertSame(1, substr_count($server, "error_page {$status} = @panelalpha_json_{$status};"));
                $this->assertMatchesRegularExpression(
                    '#location @panelalpha_json_'.$status.' \{\s*default_type application/json;\s*return '.$status.' \''.preg_quote(self::MESSAGE, '#').'\';\s*\}#',
                    $server,
                );
            }
        }
    }

    public function test_an_upstream_gateway_answer_is_not_replaced(): void
    {
        $nginx = (string) file_get_contents(base_path('../config/nginx.conf'));

        $this->assertStringNotContainsString('proxy_intercept_errors on', $nginx);
        $this->assertStringNotContainsString('fastcgi_intercept_errors on', $nginx);
    }

    public function test_the_message_is_the_one_the_api_answers_for_a_slow_engine(): void
    {
        $this->assertSame(
            self::MESSAGE,
            json_encode(['message' => \PanelAlpha\ClientArea\Support\EngineText::SAFE_UNAVAILABLE]),
        );
    }
}
