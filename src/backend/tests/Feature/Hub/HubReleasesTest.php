<?php

namespace Tests\Feature\Hub;

use Illuminate\Support\Facades\Http;
use PanelAlpha\Hub\HubReleases;
use Tests\TestCase;

final class HubReleasesTest extends TestCase
{
    public function test_the_newest_release_is_read_once_and_kept(): void
    {
        config(['hub.url' => 'https://hub.example.test/']);
        Http::fake([
            // External: the Hub release list, GET /api/v1/public/releases/{product}.
            'https://hub.example.test/api/v1/public/releases/single-server-community' => Http::response(['data' => ['latest' => [
                'version' => '2.0.1', 'publishedAt' => '2026-12-17', 'url' => 'https://github.com/panelalpha/panelalpha-single-server/releases/tag/v2.0.1', 'notes' => '',
            ]]]),
        ]);

        $releases = new HubReleases;
        $expected = ['version' => '2.0.1', 'published_at' => '2026-12-17', 'url' => 'https://github.com/panelalpha/panelalpha-single-server/releases/tag/v2.0.1', 'notes' => null];

        $this->assertSame($expected, $releases->latest('single-server-community'));
        $this->assertSame($expected, $releases->latest('single-server-community'));
        Http::assertSentCount(1);
    }

    public function test_a_list_without_a_release_names_none(): void
    {
        // Defensive (not an Engine shape): a Hub that knows no release of the product.
        Http::fake(['*' => Http::response(['data' => ['latest' => null]])]);

        $this->assertNull((new HubReleases)->latest('multi-server-business'));
    }
}
