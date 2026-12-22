<?php

namespace Tests\Feature\ClientArea\UserApi;

use PanelAlpha\ClientArea\UserApi\Tools\FileCreateTool;
use PanelAlpha\ClientArea\UserApi\Tools\FileListTool;
use PanelAlpha\ClientArea\UserApi\Tools\FileMkdirTool;
use PanelAlpha\ClientArea\UserApi\Tools\FileUploadTool;
use PanelAlpha\ClientArea\UserApi\Tools\FileWriteTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The project's account cannot write to its home directory itself, so the tools that write into a directory never
 * tell a client to leave `path` out for the home directory: every such call is refused.
 */
final class McpFileWriteDirectoryTextTest extends TestCase
{
    /**
     * @return array<string, array{class-string}>
     */
    public static function writingTools(): array
    {
        return [
            'file_create' => [FileCreateTool::class],
            'file_mkdir' => [FileMkdirTool::class],
            'file_upload' => [FileUploadTool::class],
            'file_write' => [FileWriteTool::class],
        ];
    }

    /**
     * @param  class-string<FileCreateTool|FileMkdirTool|FileUploadTool|FileWriteTool>  $tool
     */
    #[DataProvider('writingTools')]
    public function test_the_tool_schema_does_not_offer_the_home_directory_as_the_target(string $tool): void
    {
        $description = (string) ($tool::definition()['inputSchema']['properties']['path']['description'] ?? '');

        $this->assertStringNotContainsString('leave it out for the home directory', $description);
        $this->assertStringContainsString('home directory itself is read-only', $description);
    }

    /**
     * @param  class-string<FileUploadTool|FileWriteTool>  $tool
     */
    #[DataProvider('documentedRoutes')]
    public function test_the_route_document_does_not_offer_the_home_directory_as_the_target(string $tool): void
    {
        $description = (string) ($tool::routeBody()['properties']['path']['description'] ?? '');

        $this->assertStringNotContainsString('leave it out for the home directory', $description);
        $this->assertStringContainsString('home directory itself is read-only', $description);
    }

    /**
     * @return array<string, array{class-string}>
     */
    public static function documentedRoutes(): array
    {
        return [
            'file_upload' => [FileUploadTool::class],
            'file_write' => [FileWriteTool::class],
        ];
    }

    public function test_the_listing_still_reads_the_home_directory_without_a_path(): void
    {
        $description = (string) (FileListTool::definition()['inputSchema']['properties']['path']['description'] ?? '');

        $this->assertStringContainsString('leave it out for the home directory itself', $description);
    }
}
