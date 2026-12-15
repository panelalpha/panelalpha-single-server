<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The "add new" dialog of a user without an active service. A suspended or cancelled service is not "no plan", so
 * the dialog names the state of the service instead of offering to order one.
 */
class OnboardingInactiveServiceTextTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function inactiveServiceTitles(): array
    {
        return [
            'suspended service' => ['serviceSuspended.title', 'This service is suspended.'],
            'cancelled service' => ['serviceCancelled.title', 'This service is cancelled.'],
        ];
    }

    #[DataProvider('inactiveServiceTitles')]
    public function test_the_add_new_dialog_names_an_inactive_service(string $key, string $text): void
    {
        // CA: src/frontend/client-area/src/app/i18n.ts:59 (the bundle i18next loads)
        $response = $this->getJson('/api/en/translation.json');

        // CA reads: src/frontend/client-area/src/views/onboarding/modals/OnboardingZeroDataModal.vue:14 (the title of the zero-data step, keyed by zeroDataServiceKey in src/frontend/client-area/src/views/onboarding/onboarding-service.ts:75-82)
        $response->assertOk();
        $this->assertSame($text, $response->json('heading')['onboarding'][$key] ?? null);
    }
}
