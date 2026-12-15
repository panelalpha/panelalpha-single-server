<?php

namespace Tests\Feature\Docs;

/**
 * Uncited stubs of the paid suites (edition-pro, admin-area-controller and
 * edition-multi tests) per file, keyed by the path from the repository root and
 * the normalised stub text. {@see AdminAreaCitationGuardTest} compares like
 * {@see CACitationGuardTest} does with {@see CACitationBaseline}: the counts may
 * only shrink.
 *
 * The entries are stubs whose call or response key the Client Area base ships
 * (`src/frontend/client-area`) does not use (`/api/logo.png`, `/mcp/check`, the
 * site-protection routes, the shared-access GET, response keys only API clients
 * read), so they carry no citation rather than one pointing at an unrelated line.
 * Cite such a stub again (and lower its entry) once a Client Area or Admin Area
 * SPA line uses it.
 */
final class AdminAreaCitationBaseline
{
    /** @var array<string, array<string, positive-int>> */
    public const OFFENDERS = [
        'src/packages/admin-area-controller/tests/AdminArea/BrandingLogoScriptTest.php' => [
            'request: $logo = $this->get(\'/api/logo.png\')->assertOk();' => 2,
        ],
        'src/packages/admin-area-controller/tests/AdminArea/BrandingPlanFeatureTest.php' => [
            'request: $logo = $this->get(\'/api/logo.png\')->assertOk();' => 2,
        ],
        'src/packages/admin-area-controller/tests/AdminArea/ClientAreaBrandingTest.php' => [
            'request: $logo = $this->get(\'/api/logo.png\')->assertOk();' => 2,
            'request: $this->get(\'/api/logo.png\')->assertOk()->assertHeader(\'Content-Type\', \'image/png\');' => 1,
        ],
        'src/packages/admin-area-controller/tests/AdminArea/PlanBackupLimitsTest.php' => [
            'reads: ->assertJsonPath(\'success\', true);' => 1,
        ],
        'src/packages/admin-area-controller/tests/AdminArea/SeoSettingsTest.php' => [
            'request: $response = $this->get(\'/api/seo-image/social.png\')->assertOk();' => 1,
            'request: $this->get(\'/api/seo-image/missing.png\')->assertNotFound();' => 1,
        ],
        'src/packages/edition-multi/tests/ClientArea/MultiCrossServerRestoreTest.php' => [
            'reads: ->assertJsonPath(\'meta.copied_to_other_server\', true)' => 1,
            'reads: ->assertJsonPath(\'meta.not_restored\', [\'extra_domains\', \'certificates\', \'cron_jobs\', \'ftp_logins\', \'php\', \'site_password\', \'access_rules\'])' => 1,
            'reads: ->assertJsonPath(\'meta.note\', __(\'client-area::general.restored_elsewhere_note_general\'));' => 1,
        ],
        'src/packages/edition-pro/tests/ClientArea/InactiveServiceRefusalCauseTest.php' => [
            'reads: $this->api(\'GET\', \'/projects\', $rest)->assertForbidden()->assertJsonPath(\'message\', \'Service suspended\');' => 1,
            'request: $check = $this->getJson(\'/mcp/check\', [\'Authorization\' => \'Bearer \'.$mcp]);' => 1,
        ],
        'src/packages/edition-pro/tests/ClientArea/SharedAccessTest.php' => [
            'request: $this->actingAs($this->alice)->getJson($url)->assertOk()->assertJsonPath(\'data.0.apply_to_stagings\', true);' => 1,
        ],
        'src/packages/edition-pro/tests/ClientArea/UserApiFixtures.php' => [
            'request: return $this->call($method, \'/api\'.$path, [], [], [], $server, $body);' => 1,
        ],
        'src/packages/edition-pro/tests/ClientArea/UserApiKillSwitchTest.php' => [
            'request: $this->assertSame(403, $this->getJson(\'/mcp/check\', [\'Authorization\' => \'Bearer \'.$connectAi])->getStatusCode());' => 1,
            'request: $this->assertSame(403, $this->getJson(\'/mcp/check\', [\'Authorization\' => \'Bearer \'.$mcp])->getStatusCode());' => 1,
        ],
        'src/packages/edition-pro/tests/ClientArea/UserApiMcpEdgesTest.php' => [
            'request: $check = $this->getJson(\'/mcp/check\', [\'Authorization\' => \'Bearer \'.$plain]);' => 1,
        ],
        'src/packages/edition-pro/tests/ClientArea/UserApiMcpRouterTest.php' => [
            'request: $invalid = $this->getJson(\'/mcp/check\', [\'Authorization\' => \'Bearer \'.$rest]);' => 1,
            'request: $this->assertSame(403, $this->getJson(\'/mcp/check\', [\'Authorization\' => \'Bearer \'.$plain])->status());' => 1,
            'request: $valid = $this->getJson(\'/mcp/check\', [\'Authorization\' => \'Bearer \'.$plain]);' => 1,
        ],
        'src/packages/edition-pro/tests/EditionPro/CloudflareTunnelTest.php' => [
            'reads: ->assertJsonPath(\'data.account_name\', \'Customer Ltd\');' => 1,
        ],
        'src/packages/edition-pro/tests/EditionPro/SiteProtectionTest.php' => [
            'reads: ->assertJsonPath(\'data.ip_access.supported\', true);' => 1,
            'request: $this->actingAs($developer)->putJson("/api/projects/{$id}/site-protection/password", [\'password\' => \'s3cret\'])->assertOk();' => 1,
            'request: $this->actingAs($this->alice)->putJson("/api/projects/{$id}/site-protection/password", [\'password\' => \'s3cret\'])->assertOk();' => 1,
            'request: $this->actingAs($viewOnly)->putJson("/api/projects/{$id}/site-protection/password", [\'password\' => \'s3cret\'])->assertForbidden();' => 1,
        ],
    ];
}
