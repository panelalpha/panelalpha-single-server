<?php

namespace Tests\Feature;

use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * A Client Area upload over `client_max_body_size` is refused by nginx before it
 * reaches PHP; the front server answers a JSON body in the CA's error shape
 * (`{message}`), which `Api.getErrorMessages` reads, not nginx's HTML page. An
 * upstream 413 (Laravel's PostTooLargeException) keeps its own JSON.
 *
 * The behaviour is proven against the real image by `check-container-prod.sh`;
 * this class pins the wiring so it cannot be dropped silently (the PHP test
 * image has no nginx).
 *
 * @see src/config/nginx.conf
 * @see src/backend/scripts/check-container-prod.sh
 */
final class NginxErrorResponsesTest extends TestCase
{
    private function nginx(): string
    {
        return (string) file_get_contents(base_path('../config/nginx.conf'));
    }

    public function test_the_front_server_answers_json_413(): void
    {
        $nginx = $this->nginx();

        // One front server: the CA (:80). The backend server (:82) is an
        // internal hop and never sees the client body limit itself.
        $this->assertSame(1, substr_count($nginx, 'error_page 413 = @panelalpha_json_413;'));
        $this->assertSame(1, substr_count($nginx, 'location @panelalpha_json_413 {'));
        $this->assertSame(1, substr_count($nginx, 'return 413 \'{"message":"The uploaded file is too large."}\';'));
        // JSON in the 413 location itself (the /api 404 location has its own).
        $this->assertMatchesRegularExpression('#location @panelalpha_json_413 \{\s*default_type application/json;\s*return 413 #', $nginx);
    }

    public function test_the_backend_server_does_not_answer_for_the_client_body_limit(): void
    {
        // :82 binds loopback and only nginx reaches it; the front server has
        // already rejected an over-limit body, so :82 must not carry the page.
        $nginx = $this->nginx();
        $backend = substr($nginx, (int) strpos($nginx, 'listen '.TestNetwork::LOOPBACK.':82 default_server;'));

        $this->assertStringNotContainsString('error_page 413', $backend);
    }
}
