<?php

namespace Tests\Feature\ClientArea\UserApi;

use PanelAlpha\ClientArea\UserApi\Tools\PhpErrorLogGetTool;
use PanelAlpha\ClientArea\UserApi\Tools\WebserverLogGetTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The log tools page a log by bytes from its end: `size` is the log's size
 * that page 1 answered (LogService::logPage(), LogWindow), sent back so the
 * later pages stay put; it is not a page length.
 */
final class LogToolPagingTest extends TestCase
{
    /**
     * @return array<string, array{class-string}>
     */
    public static function tools(): array
    {
        return [
            'webserver_log_get' => [WebserverLogGetTool::class],
            'php_error_log_get' => [PhpErrorLogGetTool::class],
        ];
    }

    /**
     * @param  class-string  $tool
     */
    #[DataProvider('tools')]
    public function test_size_is_described_as_the_log_size_in_bytes_not_lines_per_page(string $tool): void
    {
        /** @var array{description: string, inputSchema: array{properties: array<string, array<string, mixed>>}} $definition */
        $definition = $tool::definition();
        $size = (string) ($definition['inputSchema']['properties']['size']['description'] ?? '');

        $this->assertStringNotContainsStringIgnoringCase('lines per page', $size);
        $this->assertStringContainsString('size in bytes as page 1 answered it', $size);
        $this->assertStringContainsString('`pages` counts them', $definition['description']);
    }
}
