<?php

namespace Tests\Feature\ClientArea\UserApi;

use PanelAlpha\ClientArea\UserApi\Tools\Engine\FileFetchTool;
use Tests\TestCase;

/**
 * The panel answers an Engine refusal of `file_fetch` as a status and a `message`, never with the Engine's
 * `problems[]`, so the tool does not promise refusal codes a client could never read.
 */
final class FileFetchToolRefusalTextTest extends TestCase
{
    public function test_the_description_names_the_refusal_the_panel_answers(): void
    {
        $description = (string) FileFetchTool::definition()['description'];

        $this->assertStringNotContainsString('problems[', $description);
        $this->assertStringNotContainsString('EGRESS_ALLOW_PRIVATE', $description);
        $this->assertStringContainsString('`message`', $description);
    }
}
