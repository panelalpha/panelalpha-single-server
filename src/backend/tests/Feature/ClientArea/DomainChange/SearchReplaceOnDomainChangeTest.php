<?php

namespace Tests\Feature\ClientArea\DomainChange;

use Illuminate\Support\Facades\Event;
use PanelAlpha\ClientArea\Events\ProjectDomainChanged;
use PanelAlpha\ClientArea\Listeners\ForgetSslCheckOnDomainChange;
use PanelAlpha\ClientArea\Listeners\SearchReplaceOnDomainChange;
use Tests\TestCase;

/**
 * The WordPress URL rewrite after a committed domain rename is
 * `SearchReplaceOnDomainChange`, beside the listener that drops the old names'
 * ssl-check the only `ProjectDomainChanged` listener (the
 * Engine's rename deletes the old main domain's tunnels itself), registered once
 * by the controller. `DomainChangeTest` pins the behaviour end-to-end.
 */
final class SearchReplaceOnDomainChangeTest extends TestCase
{
    public function test_the_controller_runs_the_search_replace_and_forgets_the_ssl_check(): void
    {
        $listeners = Event::getRawListeners()[ProjectDomainChanged::class] ?? [];

        $this->assertSame([SearchReplaceOnDomainChange::class, ForgetSslCheckOnDomainChange::class], $listeners);
    }

    public function test_the_legacy_listener_is_gone(): void
    {
        $this->assertFalse(class_exists('PanelAlpha\\ClientAreaLegacy\\Listeners\\SearchReplaceOnDomainChange'));
    }
}
