<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * A bare `abort(404)` under `/api` answers "Not found", not an empty message
 * the Client Area would show as an empty error box; a 404 with its own text
 * keeps it. The routes are this test's own, so they are sent through the
 * kernel directly (no Client Area call site to cite).
 */
final class BareNotFoundMessageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware('api')->get('/api/test-bare-404', fn () => abort(404));
        Route::middleware('api')->get('/api/test-own-404', fn () => abort(404, 'No such zone.'));
    }

    /**
     * @return array{int, mixed}
     */
    private function answer(string $uri): array
    {
        $response = $this->app->handle(Request::create($uri, 'GET', server: ['HTTP_ACCEPT' => 'application/json']));

        return [$response->getStatusCode(), json_decode((string) $response->getContent(), true)];
    }

    public function test_a_bare_404_says_not_found(): void
    {
        $this->assertSame([404, ['message' => 'Not found']], $this->answer('/api/test-bare-404'));
    }

    public function test_a_404_with_its_own_message_keeps_it(): void
    {
        $this->assertSame([404, ['message' => 'No such zone.']], $this->answer('/api/test-own-404'));
    }
}
