<?php

namespace Tests\Feature\ClientArea;

use Tests\Support\SpaTaskRoutes;
use Tests\TestCase;

/**
 * The Community panel routes every address its Tasks page reads ({@see SpaTaskRoutes}).
 */
class SpaTaskRoutesTest extends TestCase
{
    use SpaTaskRoutes;

    public function test_the_tasks_page_addresses_are_routed(): void
    {
        $this->assertTheSpaTaskAddressesAreRouted();
    }
}
