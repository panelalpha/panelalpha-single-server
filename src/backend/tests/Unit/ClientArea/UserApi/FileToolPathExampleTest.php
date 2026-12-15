<?php

namespace Tests\Unit\ClientArea\UserApi;

use PanelAlpha\ClientArea\UserApi\Tools\FileContentsTool;
use Tests\TestCase;

/**
 * A panel project's home holds `<domain>/public_html`, so `file_contents`'s
 * example path has the domain folder, as the Engine file tools' examples do
 * (`/example.com/public_html`).
 */
final class FileToolPathExampleTest extends TestCase
{
    public function test_the_file_contents_example_path_starts_at_the_domain_folder(): void
    {
        $description = FileContentsTool::definition()['inputSchema']['properties']['path']['description'] ?? '';

        $this->assertIsString($description);
        $this->assertStringContainsString('`example.com/public_html/index.php`', $description);
        $this->assertStringNotContainsString('`public_html/index.php`', $description);
    }
}
