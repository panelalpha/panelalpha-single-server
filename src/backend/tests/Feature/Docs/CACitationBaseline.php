<?php

namespace Tests\Feature\Docs;

/**
 * Uncited Client Area request/reads stubs per test file, keyed by normalised stub
 * text. The counts may only shrink: {@see CACitationGuardTest} fails when a file
 * gains an uncited stub and when a file loses one without its entry here being
 * lowered.
 *
 * The entries are stubs whose call or response key the Client Area base ships
 * (`src/frontend/client-area`) does not use (for example the mark-as-read and
 * manual-backup answers, the backup key usage count), so they carry no citation
 * rather than one pointing at an unrelated line. Cite such a stub again (and
 * lower its entry) once the Client Area uses it.
 */
final class CACitationBaseline
{
    /** @var array<string, array<string, positive-int>> */
    public const OFFENDERS = [
        'tests/Feature/Account/NotificationTest.php' => [
            'reads: ->assertExactJson([\'message\' => \'Not found\']);' => 1,
            'reads: ->assertExactJson([\'success\' => true]);' => 1,
        ],
        'tests/Feature/ApiKeys/ApiKeyGateTest.php' => [
            'reads: $this->send(\'GET\', \'/api/gate-test/describe\', $limited)->assertOk()->assertExactJson([\'described\' => true]);' => 1,
            'reads: $this->send(\'GET\', \'/api/gate-test/projects/alice\', $plain)->assertOk()->assertExactJson([\'user\' => $owner->id, \'key\' => 1]);' => 1,
            'request: $this->getJson(\'/api/gate-test/projects/alice\')->assertUnauthorized();' => 1,
            'request: return $this->withServerVariables([\'REMOTE_ADDR\' => $ip ?? TestNetwork::LOOPBACK])->json($method, $uri, [], [\'Authorization\' => \'Bearer \'.$plain]);' => 1,
        ],
        'tests/Feature/Auth/AccountSessionFixesTest.php' => [
            'request: $this->get(\'/oauth/device\')->assertNotFound();' => 1,
            'request: $this->get(\'/oauth/device/authorize\')->assertNotFound();' => 1,
            'request: $this->postJson(\'/oauth/token\', [\'grant_type\' => \'nope\']);' => 1,
        ],
        'tests/Feature/Auth/PasswordConfirmationTest.php' => [
            'reads: ->assertJson([\'confirmed\' => false]);' => 1,
            'reads: ->assertJson([\'confirmed\' => true]);' => 1,
        ],
        'tests/Feature/ClientArea/Deploy/DeployInputRefusalsTest.php' => [
            'reads: ->assertJsonPath(\'data.cancelled\', true);' => 1,
        ],
        'tests/Feature/ClientArea/Deploy/DeployLogTest.php' => [
            'reads: ->assertJsonPath(\'data.cancelled\', true);' => 1,
        ],
        'tests/Feature/ClientArea/Deploy/ScreenshotTest.php' => [
            'reads: ->assertJsonPath(\'base64\', base64_encode(\'jpeg-bytes\'));' => 1,
        ],
        'tests/Feature/ClientArea/Git/GitTest.php' => [
            'reads: ->assertJsonPath(\'data.created\', false)' => 1,
            'reads: ->assertJsonPath(\'data.hosts.0.pinned\', \'scanned\');' => 1,
        ],
        'tests/Feature/ClientArea/Hosting/BackupTest.php' => [
            'reads: ->assertJsonPath(\'data.database\', false)' => 1,
            'reads: ->assertJsonPath(\'data.database\', true);' => 1,
            'reads: ->assertJsonPath(\'data.directory\', true);' => 1,
        ],
        'tests/Feature/ClientArea/Hosting/CloudflareTunnelTest.php' => [
            'request: $this->actingAs($user)->getJson(\'/api/projects/999999/cloudflare-tunnel\')->assertNotFound();' => 1,
            'request: $this->getJson(\'/api/projects/1/cloudflare-tunnel\')->assertUnauthorized();' => 1,
        ],
        'tests/Feature/ClientArea/Hosting/CronCreateTimeoutTest.php' => [
            'reads: ->assertJsonPath(\'data.hash\', \'d3d2d0b5\');' => 1,
        ],
        'tests/Feature/ClientArea/Hosting/CronWriteEngineFaultTest.php' => [
            'reads: ->assertJsonPath(\'data.hash\', \'c09677a4\');' => 1,
            'reads: ->assertJsonPath(\'data.hash\', \'d9b09a35\');' => 1,
        ],
        'tests/Feature/ClientArea/Hosting/RestoreLatestBackupTest.php' => [
            'reads: ->assertJsonPath(\'data\', null)' => 1,
            'reads: ->assertJsonPath(\'restore_in_progress\', true);' => 1,
        ],
        'tests/Feature/ClientArea/Hosting/SiteProtectionTest.php' => [
            'reads: ->assertJsonPath(\'data.ip_access\', [\'supported\' => false, \'enforced\' => null, \'rules\' => []]);' => 1,
            'reads: ->assertJsonPath(\'data.ip_access.enforced\', true)' => 1,
            'reads: ->assertJsonPath(\'data.ip_access.rules\', [[' => 1,
            'reads: ->assertJsonPath(\'data.ip_access.supported\', true)' => 1,
            'reads: ->assertJsonPath(\'data.ip_access.supported\', true);' => 1,
            'reads: ->assertJsonPath(\'data.password\', [\'enabled\' => false, \'username\' => null, \'username_supported\' => false])' => 1,
            'reads: ->assertJsonPath(\'data.password\', [\'enabled\' => true, \'username\' => \'guest\', \'username_supported\' => true])' => 1,
            'reads: ->assertJsonPath(\'data.password.enabled\', true);' => 1,
            'reads: ->assertJsonPath(\'errors.address.0\', \'The project already has a deny rule for \'.TestNetwork::public2(7).\'.\');' => 1,
            'reads: ->assertJsonPath(\'errors.address.0\', IpAccessRuleRequest::INVALID_ADDRESS);' => 1,
            'reads: ->assertJsonValidationErrors(\'action\');' => 1,
            'reads: ->assertJsonValidationErrors(\'username\');' => 1,
            'request: $response = $this->actingAs($user)->putJson("/api/projects/{$application->id}/site-protection/password", [\'password\' => \' with spaces \', \'username\' => \'guest\'])' => 1,
            'request: $this->actingAs($user)->deleteJson("/api/projects/{$application->id}/site-protection/ip-rules/a1b2c3d4e5f60718")->assertForbidden();' => 1,
            'request: $this->actingAs($user)->deleteJson("/api/projects/{$application->id}/site-protection/ip-rules/a1b2c3d4e5f60718")->assertOk();' => 1,
            'request: $this->actingAs($user)->deleteJson("/api/projects/{$application->id}/site-protection/password")->assertForbidden();' => 1,
            'request: $this->actingAs($user)->deleteJson("/api/projects/{$application->id}/site-protection/password")->assertOk();' => 1,
            'request: $this->actingAs($user)->getJson(\'/api/projects/999999/site-protection\')->assertNotFound();' => 1,
            'request: $this->actingAs($user)->postJson("/api/projects/{$application->id}/site-protection/ip-rules", [\'action\' => \'allow\', \'address\' => $address])' => 1,
            'request: $this->actingAs($user)->postJson("/api/projects/{$application->id}/site-protection/ip-rules", [\'action\' => \'block\', \'address\' => TestNetwork::public(7)])' => 1,
            'request: $this->actingAs($user)->postJson("/api/projects/{$application->id}/site-protection/ip-rules", [\'action\' => \'deny\', \'address\' => \' \'.TestNetwork::net(\'PUBLIC_2\').\' \', \'note\' => \'office\'])' => 1,
            'request: $this->actingAs($user)->postJson("/api/projects/{$application->id}/site-protection/ip-rules", [\'action\' => \'deny\', \'address\' => TestNetwork::public2(7)])' => 2,
            'request: $this->actingAs($user)->postJson("/api/projects/{$application->id}/site-protection/ip-rules", [\'action\' => \'deny\', \'address\' => TestNetwork::public2(7)])->assertForbidden();' => 1,
            'request: $this->actingAs($user)->putJson("/api/projects/{$application->id}/site-protection/password", [\'password\' => \'s3cret\', \'username\' => \'guest\'])' => 1,
            'request: $this->actingAs($user)->putJson("/api/projects/{$application->id}/site-protection/password", [\'password\' => \'s3cret\'])' => 1,
            'request: $this->actingAs($user)->putJson("/api/projects/{$application->id}/site-protection/password", [\'password\' => \'x\', \'username\' => \'a:b\'])' => 1,
            'request: $this->actingAs($user)->putJson("/api/projects/{$application->id}/site-protection/password", [\'password\' => \'x\'])->assertForbidden();' => 1,
            'request: $this->getJson(\'/api/projects/1/site-protection\')->assertUnauthorized();' => 1,
        ],
        'tests/Feature/ClientArea/Import/WordPressImportTest.php' => [
            'request: $this->actingAs($user)->get(\'/api/instances/import/download-plugin\')->assertNotFound();' => 1,
            'request: $this->actingAs($user)->get(\'/api/projects/import/download-plugin\')->assertNotFound();' => 1,
            'request: $this->actingAs($user)->getJson(\'/api/projects/import/plugin\')->assertNotFound();' => 1,
        ],
        'tests/Feature/ClientArea/Mcp/McpGateTest.php' => [
            'request: $response = $this->json($method, $uri, [\'jsonrpc\' => \'2.0\'], $bearer === null ? [] : [\'Authorization\' => \'Bearer \'.$bearer]);' => 1,
            'request: $this->assertUnauthenticated($this->json($method, $uri, [\'jsonrpc\' => \'2.0\'], [\'Authorization\' => \'Bearer \'.$bearer]));' => 2,
            'request: $this->assertUnauthenticated($this->json($method, $uri, [\'jsonrpc\' => \'2.0\'], [\'Authorization\' => \'Bearer 6|pAnelMintedS3cretOf40CharactersXXXXXXXXXX\']));' => 1,
            'request: $this->json($method, $uri, [\'jsonrpc\' => \'2.0\'], [\'Authorization\' => \'Bearer \'.$bearer])->assertOk();' => 1,
        ],
        'tests/Feature/ClientArea/Mcp/McpOAuthFlow.php' => [
            'request: return $this->get($uri);' => 1,
            'request: return $this->post($uri, $data);' => 1,
            'request: return $this->postJson($uri, $data);' => 1,
        ],
        'tests/Feature/ClientArea/Mcp/McpOAuthTest.php' => [
            'reads: ->assertJsonPath(\'result.serverInfo.name\', McpRouter::SERVER_NAME);' => 1,
            'reads: ->assertUnprocessable()->assertJsonValidationErrors(\'areas\');' => 1,
            'reads: ->assertUnprocessable()->assertJsonValidationErrors(\'areas.0\');' => 1,
            'reads: ->assertUnprocessable()->assertJsonValidationErrors(\'projects\');' => 1,
            'reads: ->assertUnprocessable()->assertJsonValidationErrors(\'projects.0\');' => 1,
        ],
        'tests/Feature/ClientArea/ProjectAccessTest.php' => [
            'request: $this->actingAs($user)->getJson("/api/test/projects/{$id}/cdn")->assertForbidden();' => 1,
            'request: $this->actingAs($user)->getJson("/api/test/projects/{$id}/plugins")->assertOk();' => 1,
        ],
        'tests/Feature/ClientArea/ProjectSourceTest.php' => [
            'reads: ->assertJsonPath(\'data.archive_modes\', $modes);' => 1,
        ],
        'tests/Feature/ClientArea/UserApi/McpInternalErrorTest.php' => [
            'reads: ->assertJsonPath(\'error.code\', -32603)' => 1,
            'reads: ->assertJsonPath(\'error.message\', McpRouter::INTERNAL_ERROR_MESSAGE);' => 1,
            'reads: ->assertJsonPath(\'id\', 7)' => 1,
            'reads: ->assertJsonPath(\'jsonrpc\', \'2.0\')' => 1,
        ],
        'tests/Feature/Community/ApiAccessTest.php' => [
            'reads: ])->assertUnprocessable()->assertJsonValidationErrors([\'mcp_allowed\', \'rest_allowed\']);' => 1,
        ],
        'tests/Feature/Community/BackupKeySettingsTest.php' => [
            'reads: ->assertJsonPath(\'code\', BackupKeyRefusal::KEY_NOT_FOUND);' => 1,
            'request: $this->actingAs($this->owner)->getJson(self::URL.\'/keys/\'.$fingerprint.\'/usage\')' => 1,
        ],
        'tests/Feature/Community/EngineToolsTest.php' => [
            'reads: $response->assertJsonPath(\'username\', \'site1\');' => 2,
            'reads: ->assertExactJson([\'exit_code\' => 0, \'stdout\' => \'akismet\', \'stderr\' => \'\']);' => 1,
            'request: $answer = $this->actingAs($this->owner)->getJson(\'/api/projects/1/tasks/7\')->assertNotFound();' => 1,
            'request: $refused = $this->actingAs($this->owner)->postJson(\'/api/projects/1/ssh/command\', [\'command\' => \'ls\'])->assertForbidden();' => 1,
            'request: $refused = $this->postJson(\'/api/projects/1/wp/command\', [\'args\' => [\'plugin\', \'list\']], [\'Authorization\' => \'Bearer \'.$limited])->assertForbidden();' => 1,
            'request: $status = $this->getJson(\'/api/server/firewall/status\', [\'Authorization\' => \'Bearer \'.$this->restKey()]);' => 1,
            'request: $this->actingAs($this->owner)->postJson(\'/api/projects/1/wp/command\', [\'args\' => [\'plugin\', \'list\']])' => 1,
            'request: $this->actingAs($this->owner)->postJson(\'/api/projects/1/wp/command\', [\'args\' => [\'plugin\', \'list\']])->assertOk();' => 1,
            'request: $this->deleteJson(\'/api/server/firewall/rules/7\', [], [\'Authorization\' => \'Bearer \'.$this->restKey()])->assertOk();' => 1,
            'request: $this->getJson(\'/api/projects/1/backups/5\', [\'Authorization\' => \'Bearer \'.$this->restKey()])->assertOk();' => 1,
            'request: $this->getJson(\'/api/server/firewall/status\', [\'Authorization\' => \'Bearer \'.$rest])->assertForbidden();' => 2,
            'request: $this->json($method, $uri, [], [\'Authorization\' => \'Bearer \'.$plain])->assertNotFound();' => 1,
            'request: $this->postJson(\'/api/projects/1/wp/command\', [\'args\' => [\'plugin\', \'list\']], [\'Authorization\' => \'Bearer \'.$plain])->assertOk();' => 1,
            'request: $this->putJson(\'/api/projects/2/mysql/users/site2_wp/rename\', [\'new_dbuser\' => \'wp2\'], [\'Authorization\' => \'Bearer \'.$this->restKey()])->assertOk();' => 1,
        ],
        'tests/Feature/Community/FreeUserApiTest.php' => [
            'request: $this->actingAs($this->owner)->getJson(\'/api/community/api-tokens\')->assertNotFound();' => 1,
            'request: $this->getJson(\'/api/engine/projects\', [\'Authorization\' => \'Bearer \'.$plain])->assertNotFound();' => 1,
            'request: return $this->json($method, \'/api\'.$path, $body, [\'Authorization\' => \'Bearer \'.$plain]);' => 1,
        ],
        'tests/Feature/Community/HubConnectTest.php' => [
            'reads: $client->postJson(\'/api/community/hub/cancel\')->assertOk()->assertJsonPath(\'status\', \'cancelled\');' => 1,
            'request: $this->withHeader(\'Origin\', self::ORIGIN)->postJson(\'/api/community/hub/cancel\')->assertUnauthorized();' => 1,
        ],
        'tests/Feature/Community/McpActivityTest.php' => [
            'request: $this->getJson(\'/mcp/check\', [\'Authorization\' => \'Bearer 6|secret\'])->assertForbidden();' => 1,
        ],
        'tests/Feature/Community/TasksTest.php' => [
            'reads: ->assertJsonPath(\'meta.current_page\', 2)' => 1,
            'reads: ->assertJsonPath(\'meta.per_page\', 100);' => 1,
        ],
        'tests/Feature/Community/UnknownFieldsTest.php' => [
            'reads: ->assertUnprocessable()->assertJsonValidationErrors([\'rest_enable\']);' => 1,
            'request: $rest = $this->postJson(\'/api/server/firewall/rules\', $arguments, [\'Authorization\' => \'Bearer \'.$this->restKey()]);' => 1,
        ],
        'tests/Feature/FreshDataDirectoryTest.php' => [
            'request: $this->get(\'/up\')->assertStatus(200);' => 1,
        ],
        'tests/Feature/Hub/GoCatalogTest.php' => [
            'reads: $this->getJson(\'/api/go/search?q=memo&limit=8\')->assertOk()->assertJsonPath(\'data.0.slug\', \'memos\');' => 1,
            'reads: ->assertJsonPath(\'reason\', \'go_unavailable\');' => 3,
            'reads: ->assertJsonPath(\'reason\', \'hub_not_connected\');' => 2,
            'request: $this->getJson(\'/api/community/go/apps\')->assertNotFound();' => 1,
            'request: $this->getJson(\'/api/community/go/apps/memos\')->assertNotFound();' => 1,
            'request: $this->getJson(\'/api/community/go/categories\')->assertNotFound();' => 1,
            'request: $this->getJson(\'/api/go/search?q=memo&limit=8\')->assertOk()->assertJsonPath(\'data.0.slug\', \'memos\');' => 1,
            'request: $this->getJson(\'/api/go/search?q=memo&limit=8\')->assertOk();' => 1,
            'request: $this->getJson(\'/api/go/search?q=memo\')->assertUnauthorized();' => 1,
        ],
        'tests/Feature/Hub/GoLicenseTokenTest.php' => [
            'reads: $apps->assertStatus(409)->assertJsonPath(\'reason\', \'hub_not_connected\');' => 1,
            'reads: $categories->assertStatus(503)->assertJsonPath(\'reason\', \'go_unavailable\');' => 1,
        ],
        'tests/Feature/McpProxyTest.php' => [
            'request: $response = $this->getJson(\'/mcp/check\', [\'Authorization\' => \'Bearer \'.$bearer]);' => 1,
        ],
        'tests/Feature/TrustedProxyTest.php' => [
            'request: $this->getJson(\'/mcp/check\', [' => 4,
        ],
    ];
}
