<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A response whose headers outgrow nginx's header buffer is a 502. An OAuth
 * redirect carries the code and the client's whole `state` in its Location,
 * longer than nginx's default one-page buffer on both hops: the front server's
 * proxy to the backend server and the backend server's FastCGI to PHP.
 *
 * The PHP test image has no nginx, so this class pins the http block of
 * `config/nginx.conf`; the real image proves it with `nginx -t`.
 *
 * @see src/config/nginx.conf
 */
final class NginxResponseHeaderBufferTest extends TestCase
{
    /** Room for a Location with a long `state`, well past one 4k page. */
    private const int HEADER_ROOM = 16 * 1024;

    /**
     * @return array<string, array{string}>
     */
    public static function hops(): array
    {
        return ['the front server to the backend server' => ['proxy'], 'the backend server to PHP' => ['fastcgi']];
    }

    #[DataProvider('hops')]
    public function test_each_hop_has_room_for_long_response_headers(string $hop): void
    {
        $http = self::httpBlock();

        $bufferSize = self::bytes(self::directive($http, "{$hop}_buffer_size"));
        [$count, $size] = preg_split('/\s+/', self::directive($http, "{$hop}_buffers")) ?: [];

        $this->assertGreaterThanOrEqual(self::HEADER_ROOM, $bufferSize);
        // nginx's default busy size is two of the larger buffer, and it must stay
        // below all buffers less one, or nginx will not start.
        $busy = 2 * max($bufferSize, self::bytes((string) $size));
        $this->assertLessThan(((int) $count - 1) * self::bytes((string) $size), $busy);
    }

    /** What the http block sets itself, before its first server. */
    private static function httpBlock(): string
    {
        $nginx = (string) file_get_contents(base_path('../config/nginx.conf'));
        $start = strpos($nginx, "\nhttp {");
        self::assertNotFalse($start, 'nginx.conf must have an http block.');
        $end = strpos($nginx, "\n    server {", $start);
        self::assertNotFalse($end, 'nginx.conf must define a server.');

        return substr($nginx, $start, $end - $start);
    }

    private static function directive(string $block, string $name): string
    {
        $found = preg_match('/^\s*'.preg_quote($name, '/').'\s+([^;]+);/m', $block, $match);
        self::assertSame(1, $found, "The http block of nginx.conf must set {$name}.");

        return trim($match[1]);
    }

    private static function bytes(string $value): int
    {
        self::assertMatchesRegularExpression('/^\d+[km]?$/i', $value);
        $unit = strtolower(substr($value, -1));

        return (int) $value * match ($unit) {
            'k' => 1024,
            'm' => 1024 * 1024,
            default => 1,
        };
    }
}
