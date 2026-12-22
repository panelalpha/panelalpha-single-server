<?php

namespace Tests\Feature\ClientArea\UserApi;

use Illuminate\Support\Facades\Artisan;
use PanelAlpha\ClientArea\Console\OpenApiExportCommand;
use PanelAlpha\ClientArea\Contracts\PlanFeatures;
use Tests\TestCase;

/**
 * Community's REST API for the website: the owner's server, settings and
 * backups are operations of its document, and it describes no paid plan.
 */
final class UserApiOpenApiExportTest extends TestCase
{
    use UserApiOpenApiExportChecks;

    protected static function exportedPlans(): array
    {
        return [PlanFeatures::COMMUNITY];
    }

    public function test_the_community_document_has_the_owners_server_and_settings_and_no_reseller_area(): void
    {
        $operations = self::operations($this->exported(PlanFeatures::COMMUNITY));

        foreach (['GET /community/settings', 'PUT /community/settings/url', 'PUT /community/backups', 'GET /server/system/info', 'PUT /server/modsec/mode', 'GET /projects/{application}/overlay'] as $operation) {
            $this->assertContains($operation, $operations);
        }
        $this->assertSame([], array_values(array_filter($operations, static fn (string $operation): bool => str_contains($operation, ' /reseller/'))));
        // What a key never calls stays out.
        $this->assertNotContains('GET /community/api-access', $operations);
        $this->assertNotContains('POST /community/backup-key/export', $operations);
        $this->assertNotContains('GET /user-api/openapi.json', $operations);
    }

    public function test_a_server_tools_own_name_is_a_required_body_field(): void
    {
        $body = $this->exported(PlanFeatures::COMMUNITY)['paths']['/server/backup-containers']['post']['requestBody']['content']['application/json']['schema'];

        $this->assertArrayHasKey('name', $body['properties']);
        $this->assertContains('name', $body['required']);
    }

    public function test_it_is_the_panels_plan_when_none_is_named_and_never_a_paid_one(): void
    {
        $this->assertSame(0, Artisan::call(OpenApiExportCommand::NAME));
        $own = Artisan::output();
        $this->assertSame($this->exportedJson(PlanFeatures::COMMUNITY), $own);

        $this->assertSame(1, Artisan::call(OpenApiExportCommand::NAME, ['--plan' => 'single-server-pro']));
        $this->assertStringContainsString('cannot describe the single-server-pro plan', Artisan::output());
    }
}
