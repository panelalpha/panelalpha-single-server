<?php

namespace Tests\Feature;

use PanelAlpha\ClientArea\UserApi\Tools\PushToLiveTool;
use PanelAlpha\ClientArea\UserApi\Tools\PushToStagingTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The Engine's push replaces every table it is given, structure and rows, so a
 * table chosen under the structure changes is replaced whole: the push dialog
 * and the push tools say so, as a user would otherwise lose the target's rows
 * without being told.
 */
class PushTablesTextTest extends TestCase
{
    public function test_the_push_dialog_says_a_structure_change_table_is_replaced_with_its_rows(): void
    {
        // CA: src/frontend/client-area/src/app/i18n.ts:59 (the bundle i18next loads)
        $response = $this->getJson('/api/en/translation.json');

        // CA reads: src/frontend/client-area/src/entities/project/instance-row-actions.ts:420 (the structure change tables' tooltip)
        $response->assertOk();
        $tooltip = (string) ($response->json('tooltip')['instance']['pushToLive.structuralChangeTables'] ?? '');
        $this->assertStringContainsString('replaced completely', $tooltip);
        $this->assertStringContainsString('rows', $tooltip);
    }

    /**
     * @return array<string, array{class-string}>
     */
    public static function pushTools(): array
    {
        return ['push to live' => [PushToLiveTool::class], 'push to staging' => [PushToStagingTool::class]];
    }

    /**
     * @param  class-string<PushToLiveTool|PushToStagingTool>  $tool
     */
    #[DataProvider('pushTools')]
    public function test_the_push_tools_say_a_structure_change_table_is_replaced_with_its_rows(string $tool): void
    {
        $description = (string) ($tool::definition()['inputSchema']['properties']['structural_change_tables']['description'] ?? '');

        $this->assertStringContainsString('rows included', $description);
    }
}
