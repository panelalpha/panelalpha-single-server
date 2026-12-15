<?php

namespace Tests\Feature\ClientArea\UserApi;

use PanelAlpha\ClientArea\UserApi\Tools\FilePasteTool;
use PanelAlpha\ClientArea\UserApi\Tools\FileZipTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The selected files of `file_zip` and `file_paste` are paths from the project's home directory, not from the `path`
 * the tool also takes, and the schema says so.
 */
final class McpFileSelectionPathsTest extends TestCase
{
    /**
     * @return array<string, array{class-string, string}>
     */
    public static function selections(): array
    {
        return [
            'file_zip files' => [FileZipTool::class, 'files'],
            'file_zip directories' => [FileZipTool::class, 'directories'],
            'file_paste files' => [FilePasteTool::class, 'files'],
            'file_paste directories' => [FilePasteTool::class, 'directories'],
        ];
    }

    /**
     * @param  class-string<FileZipTool|FilePasteTool>  $tool
     */
    #[DataProvider('selections')]
    public function test_the_schema_says_the_selection_is_home_relative(string $tool, string $property): void
    {
        $description = (string) ($tool::definition()['inputSchema']['properties'][$property]['description'] ?? '');

        $this->assertStringContainsString('from the project\'s home directory', $description);
    }
}
