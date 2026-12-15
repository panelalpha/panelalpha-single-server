<?php

namespace Tests\Feature\ClientArea;

use PanelAlpha\ClientArea\Access\CommunityPlanFeatures;
use PanelAlpha\ClientArea\Access\PlanFeature;
use PanelAlpha\ClientArea\Contracts\LicenceType;
use PanelAlpha\ClientArea\Contracts\PlanFeatures;
use Tests\TestCase;

/**
 * The plan and its features ({@see PlanFeatures}): Community is the controller's
 * default and offers none of the paid features, only the keys limited to some
 * projects every plan has; the table names every plan and only known features.
 */
final class PlanFeaturesTest extends TestCase
{
    public function test_community_is_the_community_plan_and_offers_no_paid_feature(): void
    {
        $plan = app(PlanFeatures::class);

        $this->assertInstanceOf(CommunityPlanFeatures::class, $plan);
        $this->assertSame(PlanFeatures::COMMUNITY, $plan->plan());
        foreach (PlanFeature::ALL as $feature) {
            $this->assertSame($feature === PlanFeature::PROJECT_SCOPED_KEYS, $plan->has($feature), $feature);
        }
    }

    public function test_every_plan_makes_keys_limited_to_some_projects(): void
    {
        foreach (array_keys(PlanFeature::TABLE) as $plan) {
            $this->assertTrue(PlanFeature::offers($plan, PlanFeature::PROJECT_SCOPED_KEYS), $plan);
        }
    }

    public function test_the_table_names_every_plan_and_only_known_features(): void
    {
        $this->assertSame(
            [PlanFeatures::COMMUNITY, LicenceType::COMMUNITY, LicenceType::PRO, LicenceType::BUSINESS, LicenceType::MULTI_SERVER_BUSINESS],
            array_keys(PlanFeature::TABLE),
        );

        $constants = (new \ReflectionClass(PlanFeature::class))->getConstants();
        unset($constants['ALL'], $constants['TABLE']);
        $this->assertSame(array_values($constants), PlanFeature::ALL, 'PlanFeature::ALL lists every feature constant');

        foreach (PlanFeature::TABLE as $plan => $features) {
            $this->assertSame([], array_values(array_diff($features, PlanFeature::ALL)), "{$plan} names an unknown feature");
            $this->assertSame($features, array_values(array_unique($features)), "{$plan} names a feature twice");
        }
    }

    /**
     * Business is a plan sold for one server (`single-server-business`) and for
     * several (`multi-server-business`): the two differ only in what needs several
     * servers and in the single-server Hub sign-in, so a Business feature is
     * never one of the multi-server plan alone.
     */
    public function test_business_offers_the_same_features_on_one_server_and_on_several(): void
    {
        $single = PlanFeature::TABLE[LicenceType::BUSINESS];
        $multi = PlanFeature::TABLE[LicenceType::MULTI_SERVER_BUSINESS];

        $this->assertSame([PlanFeature::MULTI_SERVER], array_values(array_diff($multi, $single)));
        $this->assertSame([PlanFeature::ADMIN_HUB_LOGIN], array_values(array_diff($single, $multi)));
        foreach ([LicenceType::BUSINESS, LicenceType::MULTI_SERVER_BUSINESS] as $business) {
            $this->assertTrue(PlanFeature::offers($business, PlanFeature::PROJECT_TEMPLATES), $business);
        }
        foreach ([PlanFeatures::COMMUNITY, LicenceType::COMMUNITY, LicenceType::PRO] as $plan) {
            $this->assertFalse(PlanFeature::offers($plan, PlanFeature::PROJECT_TEMPLATES), $plan);
        }
    }

    /**
     * Extendify, the AI onboarding solution, is a Business feature: Pro and
     * Community refuse it.
     */
    public function test_extendify_is_offered_by_business_only(): void
    {
        foreach ([LicenceType::BUSINESS, LicenceType::MULTI_SERVER_BUSINESS] as $business) {
            $this->assertTrue(PlanFeature::offers($business, PlanFeature::EXTENDIFY), $business);
        }
        foreach ([PlanFeatures::COMMUNITY, LicenceType::COMMUNITY, LicenceType::PRO] as $plan) {
            $this->assertFalse(PlanFeature::offers($plan, PlanFeature::EXTENDIFY), $plan);
        }
    }

    /**
     * 10Web, the AI website builder onboarding solution, is a Business
     * feature: Pro and Community refuse it.
     */
    public function test_ten_web_is_offered_by_business_only(): void
    {
        foreach ([LicenceType::BUSINESS, LicenceType::MULTI_SERVER_BUSINESS] as $business) {
            $this->assertTrue(PlanFeature::offers($business, PlanFeature::TEN_WEB), $business);
        }
        foreach ([PlanFeatures::COMMUNITY, LicenceType::COMMUNITY, LicenceType::PRO] as $plan) {
            $this->assertFalse(PlanFeature::offers($plan, PlanFeature::TEN_WEB), $plan);
        }
    }

    public function test_an_unknown_plan_offers_nothing(): void
    {
        $this->assertFalse(PlanFeature::offers('single-server-9', PlanFeature::MULTI_SERVER));
        // The numbered 1.x types are no plans: LicenceTypeName maps them to the names first.
        $this->assertFalse(PlanFeature::offers('single-server-3', PlanFeature::BRANDING));
        $this->assertFalse(PlanFeature::offers('multi-server', PlanFeature::MULTI_SERVER));
        $this->assertFalse(PlanFeature::offers(LicenceType::MULTI_SERVER_BUSINESS, 'no_such_feature'));
    }
}
