<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Events\ProjectDomainChanged;
use PanelAlpha\ClientArea\Events\ProjectDomainCreated;
use PanelAlpha\ClientArea\Events\ProjectDomainDeleted;
use PanelAlpha\ClientArea\Hosting\SslCertificateService;
use PanelAlpha\ClientArea\Models\Application;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The Engine's ssl-check of a domain is kept for a short while, and dropped
 * when the domain is added, removed or renamed: a removed domain's custom
 * certificate is gone at once, so a re-added domain must not show it.
 */
final class SslCheckAfterDomainChangeTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private int $checks = 0;

    private Application $application;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->application = $this->syncedApplication(User::factory()->create());
        Http::fake([
            'engine.example.com/api/projects/site1/domains/shop.example.com/ssl-check' => function () {
                $this->checks++;
                // Engine: core/app/Http/Controllers/User/DomainController.php:140 -> ssl-check
                return Http::response(['data' => $this->engineSslCheck('shop.example.com')]);
            },
        ]);
    }

    public function test_a_deleted_domain_is_checked_again(): void
    {
        $this->assertCheckedAgainAfter(fn () => ProjectDomainDeleted::dispatch($this->application, 'shop.example.com', ''));
    }

    public function test_an_added_domain_is_checked_again(): void
    {
        $this->assertCheckedAgainAfter(fn () => ProjectDomainCreated::dispatch($this->application, 'shop.example.com', 'addon'));
    }

    public function test_both_names_of_a_rename_are_checked_again(): void
    {
        $this->assertCheckedAgainAfter(fn () => ProjectDomainChanged::dispatch($this->application, 'shop.example.com', 'new.example.com'));
        $this->assertCheckedAgainAfter(fn () => ProjectDomainChanged::dispatch($this->application, 'old.example.com', 'shop.example.com'));
    }

    private function assertCheckedAgainAfter(callable $change): void
    {
        $ssl = app(SslCertificateService::class);
        $ssl->servedCertificate($this->application, 'shop.example.com');
        $before = $this->checks;
        $ssl->servedCertificate($this->application, 'shop.example.com');
        $this->assertSame($before, $this->checks, 'the check is reused while nothing changed');

        $change();
        $ssl->servedCertificate($this->application, 'shop.example.com');

        $this->assertSame($before + 1, $this->checks);
    }
}
