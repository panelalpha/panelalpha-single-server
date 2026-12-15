<?php

namespace Tests\Feature\ClientArea\UserApi;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PanelAlpha\ApiKeys\Gate\ApiKeyGate;
use PanelAlpha\ClientArea\UserApi\UserApiDocument;
use Tests\TestCase;

/**
 * The REST reference documents `X-RateLimit-Limit` on every key answer and the
 * 429 with `Retry-After` (ApiKeyGate).
 */
final class UserApiRateLimitDocumentTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_operation_documents_the_429_and_the_rate_limit_headers(): void
    {
        $document = (array) json_decode(app(UserApiDocument::class)->json(), true, flags: JSON_THROW_ON_ERROR);

        $components = (array) $document['components'];
        $this->assertSame(['Retry-After', 'X-RateLimit-Limit', 'X-RateLimit-Remaining'], array_values(array_intersect(['Retry-After', 'X-RateLimit-Limit', 'X-RateLimit-Remaining'], array_keys((array) $components['headers']))));
        $this->assertStringContainsString((string) ApiKeyGate::PER_KEY_PER_MINUTE, (string) $components['headers']['X-RateLimit-Limit']['description']);
        $tooMany = (array) $components['responses']['TooManyRequests'];
        $this->assertSame('#/components/headers/Retry-After', $tooMany['headers']['Retry-After']['$ref']);
        $this->assertStringContainsString(ApiKeyGate::TOO_MANY, (string) $tooMany['description']);

        $operations = 0;
        foreach ((array) $document['paths'] as $path => $item) {
            foreach ((array) $item as $method => $operation) {
                $operations++;
                $this->assertSame('#/components/responses/TooManyRequests', $operation['responses']['429']['$ref'] ?? null, "{$method} {$path}");
                $this->assertSame('#/components/headers/X-RateLimit-Limit', $operation['responses']['200']['headers']['X-RateLimit-Limit']['$ref'] ?? null, "{$method} {$path}");
            }
        }
        $this->assertGreaterThan(100, $operations);
    }
}
