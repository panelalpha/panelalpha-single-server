<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\HomePayload;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PanelAlpha\ClientArea\Access\PlanFeature;
use PanelAlpha\ClientArea\Contracts\HomeResellerBranding;
use PanelAlpha\ClientArea\Contracts\HostResellerBranding;
use PanelAlpha\ClientArea\Contracts\PlanFeatures;
use Tests\TestCase;

/**
 * A signed-in user's own reseller brand replaces the brand of the domain the
 * Client Area is opened on: what it leaves out is the panel's, and its dark
 * mode is the default of a user who never chose one.
 */
class HomeBrandDomainTest extends TestCase
{
    use RefreshDatabase;

    private const string OTHER_BRAND_DOMAIN = 'r1.example.test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PlanFeatures::class, new class implements PlanFeatures {
            public function plan(): string
            {
                return 'fake';
            }

            public function has(string $feature): bool
            {
                return $feature === PlanFeature::BRANDING;
            }
        });
        $this->app->instance(HostResellerBranding::class, new class(self::OTHER_BRAND_DOMAIN) implements HostResellerBranding {
            public function __construct(private readonly string $domain) {}

            public function forHost(string $host, array $app): array
            {
                if ($host === $this->domain) {
                    $app['theme'] = ['colors' => ['base' => '#112233'], 'style' => ['darkMode' => true], 'logo' => 'r1.png'];
                }

                return $app;
            }
        });
        $this->app->forgetInstance(HomePayload::class);
    }

    public function test_the_users_own_brand_keeps_its_dark_mode_and_the_panels_logo_on_another_resellers_domain(): void
    {
        $this->ownBrand(['colors' => ['base' => '#445566'], 'style' => ['darkMode' => false]]);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $home = $this->actingAs(User::factory()->create())->withHeader('Origin', 'https://'.self::OTHER_BRAND_DOMAIN)->getJson('/api/home');

        $home->assertOk();
        $this->assertSame('#445566', $home->json('app.theme.colors.base'));
        $this->assertFalse($home->json('app.theme.style.darkMode'));
        $this->assertNotSame('r1.png', $home->json('app.theme.logo'));
    }

    public function test_the_users_own_dark_mode_is_the_default_of_a_user_who_never_chose(): void
    {
        $this->ownBrand(['colors' => ['base' => '#112233'], 'style' => ['darkMode' => true]]);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $home = $this->actingAs(User::factory()->create(['dark_mode' => null]))->getJson('/api/home');

        $home->assertOk();
        $this->assertTrue($home->json('app.theme.style.darkMode'));
    }

    public function test_a_user_without_a_brand_of_their_own_gets_the_brand_of_the_domain(): void
    {
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $home = $this->actingAs(User::factory()->create(['dark_mode' => null]))->withHeader('Origin', 'https://'.self::OTHER_BRAND_DOMAIN)->getJson('/api/home');

        $home->assertOk();
        $this->assertSame('#112233', $home->json('app.theme.colors.base'));
        $this->assertTrue($home->json('app.theme.style.darkMode'));
        $this->assertSame('r1.png', $home->json('app.theme.logo'));
    }

    /**
     * A brand of the user's own, falling back to the logo of the theme it is
     * given, as the reseller branding does.
     *
     * @param  array<string, mixed>  $theme
     */
    private function ownBrand(array $theme): void
    {
        $this->app->instance(HomeResellerBranding::class, new class($theme) implements HomeResellerBranding {
            /** @param array<string, mixed> $theme */
            public function __construct(private readonly array $theme) {}

            public function forUser(Authenticatable $user, array $app): array
            {
                $fallback = is_array($app['theme'] ?? null) ? $app['theme'] : [];
                $app['theme'] = $this->theme + ['logo' => $fallback['logo'] ?? false];

                return ['app' => $app, 'reseller_settings' => null];
            }
        });
        $this->app->forgetInstance(HomePayload::class);
    }
}
