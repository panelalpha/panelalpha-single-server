<?php

namespace Tests\Feature\ClientArea;

use PanelAlpha\ClientArea\Support\EngineText;
use Tests\TestCase;

/**
 * The Engine refuses a WordPress core download over a present core with a
 * sentence that names the project's home path; the client's message names
 * the project instead of a path placeholder.
 */
final class CoreAlreadyPresentTextTest extends TestCase
{
    public function test_the_core_download_refusal_names_the_project_not_a_placeholder(): void
    {
        // The 409 of the Engine's core download (`Core::refuseExistingCore()`).
        $message = 'WordPress core is already present in /home/site1/site1.example.com/public_html; it is not downloaded over it.';

        $this->assertSame(
            'WordPress core is already present in this project; it is not downloaded over it.',
            EngineText::sanitize($message),
        );
    }
}
