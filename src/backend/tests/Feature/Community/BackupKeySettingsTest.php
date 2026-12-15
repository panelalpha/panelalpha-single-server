<?php

namespace Tests\Feature\Community;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use PanelAlpha\ApiKeys\Abilities;
use PanelAlpha\ApiKeys\ApiKeys;
use PanelAlpha\ClientArea\BackupKey\BackupKeyRefusal;
use PanelAlpha\ClientArea\BackupKey\BackupKeyVault;
use PanelAlpha\ClientArea\Models\ActivityLog;
use PanelAlpha\ClientArea\Models\BackupKeyEngineState;
use PanelAlpha\ClientArea\Models\UserApiToken;
use PanelAlpha\ClientArea\UserApi\Keys\ClientAreaApiRoutes;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCall;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCatalogue;
use PanelAlpha\Community\Mcp\Tools\ServerBackupKeyEnableTool;
use PanelAlpha\Community\Mcp\Tools\ServerBackupKeyGetTool;
use PanelAlpha\Community\Mcp\Tools\ServerBackupKeyRotateTool;
use PanelAlpha\Community\Mcp\Tools\ServerBackupKeySyncTool;
use PanelAlpha\Community\Mcp\Tools\ServerBackupKeyUsageTool;
use PanelAlpha\Community\Mcp\Tools\ServerMcpTools;
use PanelAlpha\ApiLogs\ApiActivityLog;
use Tests\Feature\BackupKey\FakesBackupKeyEngine;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;
use Tests\Support\TestNetwork;

/**
 * Settings > Backup key of a single-user panel (`/api/community/backup-key`):
 * the owner makes the key, exports the recovery file behind a password
 * confirmation, rotates, imports and removes an earlier key, and learns how
 * many of the server's own backups still need an earlier key before removing
 * it. No answer but the export holds a key; no API key and no MCP tool
 * reaches the export, the import or the removal; a demo panel refuses every
 * change.
 */
final class BackupKeySettingsTest extends TestCase
{
    use EngineFixtures;
    use FakesBackupKeyEngine;
    use RefreshDatabase;

    private const string URL = '/api/community/backup-key';

    private User $owner;

    /** @var list<array<string, mixed>> the backups the Engine lists for the project `shop` */
    private array $shopBackups = [];

    /** @var list<array<string, mixed>> the backups the Engine kept from deleted projects */
    private array $keptBackups = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureEngine();
        Http::preventStrayRequests();
        $this->fakeEngine();
        $this->owner = User::factory()->create();
        // A stateful origin, so Sanctum starts the session the password confirmation reads.
        $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080');
    }

    /** @return list<string> every key the panel keeps, as an Engine takes it */
    private function keptKeys(): array
    {
        return array_values(array_map(static fn ($key): string => $key->encoded(), app(BackupKeyVault::class)->all()));
    }

    /**
     * The server last listed these as earlier keys: the usage of a key neither
     * the panel nor a server keeps is a 404, as its removal is.
     */
    private function serversKeep(string ...$fingerprints): void
    {
        BackupKeyEngineState::query()->create(['engine_id' => 1, 'supported' => true, 'earlier' => array_values($fingerprints)]);
    }

    private function assertHoldsNoKey(string $body): void
    {
        $kept = $this->keptKeys();
        $this->assertNotSame([], $kept);
        foreach ($kept as $key) {
            $this->assertStringNotContainsString($key, $body);
        }
    }

    public function test_the_owner_enables_the_key_and_no_answer_holds_it(): void
    {
        // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:93 (new endpoint: the backup key has no legacy caller)
        $off = $this->actingAs($this->owner)->getJson(self::URL)->assertOk();
        $this->assertSame('off', $off->json('data.state'));
        $this->assertNull($off->json('data.fingerprint'));
        $this->assertSame([], $off->json('data.engines_waiting'));

        // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:99 (new endpoint: the backup key has no legacy caller)
        $enabled = $this->actingAs($this->owner)->postJson(self::URL)->assertOk();

        $this->assertSame('active', $enabled->json('data.state'));
        $this->assertSame(app(BackupKeyVault::class)->currentFingerprint(), $enabled->json('data.fingerprint'));
        $this->assertTrue($enabled->json('data.export_needed'));
        $this->assertNull($enabled->json('data.exported_at'));
        $this->assertSame('in_sync', $enabled->json('data.engines.0.status'));
        $this->assertHoldsNoKey((string) $enabled->getContent());
        $this->assertCount(1, $this->keysSentTo());

        // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:99 (new endpoint: the backup key has no legacy caller)
        $again = $this->actingAs($this->owner)->postJson(self::URL);
        $this->assertSame(409, $again->status());
        $this->assertSame('backup_key_already_enabled', $again->json('code'));
        $this->assertSame([__('client-area::backup_key.refusals.backup_key_already_enabled')], $again->json('errors.key'));

        // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:105 (new endpoint: the backup key has no legacy caller)
        $rotated = $this->actingAs($this->owner)->postJson(self::URL.'/rotate')->assertOk();
        $this->assertCount(1, $rotated->json('data.earlier'));
        $this->assertNotSame($enabled->json('data.fingerprint'), $rotated->json('data.fingerprint'));
        $this->assertHoldsNoKey((string) $rotated->getContent());

        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:188 (new endpoint: the backup key has no legacy caller)
        $synced = $this->actingAs($this->owner)->postJson(self::URL.'/sync')->assertOk();
        $this->assertHoldsNoKey((string) $synced->getContent());

        // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:123 (new endpoint: the backup key has no legacy caller)
        $removed = $this->actingAs($this->owner)->deleteJson(self::URL.'/keys/'.$enabled->json('data.fingerprint'))->assertOk();
        $this->assertSame([], $removed->json('data.earlier'));
        // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:123 (new endpoint: the backup key has no legacy caller)
        $current = $this->actingAs($this->owner)->deleteJson(self::URL.'/keys/'.$rotated->json('data.fingerprint'));
        $this->assertSame(422, $current->status());
        $this->assertSame('backup_key_is_current', $current->json('code'));
    }

    public function test_the_export_needs_the_password_confirmed_and_is_the_one_answer_with_the_key(): void
    {
        // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:99 (new endpoint: the backup key has no legacy caller)
        $this->actingAs($this->owner)->postJson(self::URL)->assertOk();

        // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:135 (new endpoint: the backup key has no legacy caller)
        $unconfirmed = $this->actingAs($this->owner)->postJson(self::URL.'/export');
        $this->assertSame(423, $unconfirmed->status());
        $this->assertHoldsNoKey((string) $unconfirmed->getContent());

        // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:135 (new endpoint: the backup key has no legacy caller)
        $file = $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()])->postJson(self::URL.'/export')->assertOk();

        $this->assertSame('panelalpha-backup-key', $file->json('data.format'));
        $this->assertSame($this->keptKeys(), [$file->json('data.current.key')]);
        $this->assertSame(app(BackupKeyVault::class)->currentFingerprint(), $file->json('data.current.fingerprint'));
        $this->assertStringContainsString('no-store', (string) $file->headers->get('Cache-Control'));

        // The status reminded that the key was never exported; it now says when it was and by whom.
        // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:93 (new endpoint: the backup key has no legacy caller)
        $status = $this->actingAs($this->owner)->getJson(self::URL)->assertOk();
        $this->assertFalse($status->json('data.export_needed'));
        $this->assertNotNull($status->json('data.exported_at'));
        $this->assertSame($this->owner->email, $status->json('data.exported_by'));
        // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:105 (new endpoint: the backup key has no legacy caller)
        $rotated = $this->actingAs($this->owner)->postJson(self::URL.'/rotate')->assertOk();
        $this->assertTrue($rotated->json('data.export_needed'));
        $this->assertContains('export_needed', $rotated->json('data.warnings'));

        // A guest reaches nothing.
        auth()->logout();
        // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:135 (new endpoint: the backup key has no legacy caller)
        $this->assertSame(401, $this->postJson(self::URL.'/export')->status());
    }

    public function test_an_exported_file_is_imported_and_a_wrong_paste_is_refused_without_echoing_it(): void
    {
        $pasted = base64_encode(random_bytes(32));

        // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:117 (new endpoint: the backup key has no legacy caller)
        $imported = $this->actingAs($this->owner)->postJson(self::URL.'/import', ['key' => $pasted])->assertOk();

        $this->assertSame('current', $imported->json('imported.role'));
        $this->assertSame(self::fingerprintOf($pasted), $imported->json('imported.fingerprint'));
        $this->assertSame('active', $imported->json('data.state'));
        $this->assertStringNotContainsString($pasted, (string) $imported->getContent());
        $this->assertSame([$pasted], $this->keysSentTo());

        // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:117 (new endpoint: the backup key has no legacy caller)
        $refused = $this->actingAs($this->owner)->postJson(self::URL.'/import', ['key' => 'c2VjcmV0LXRoYXQtaXMtbm90LWEta2V5']);
        $this->assertSame(422, $refused->status());
        $this->assertSame('backup_key_invalid', $refused->json('code'));
        $this->assertStringNotContainsString('c2VjcmV0LXRoYXQtaXMtbm90LWEta2V5', (string) $refused->getContent());
        // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:117 (new endpoint: the backup key has no legacy caller)
        $this->assertSame(422, $this->actingAs($this->owner)->postJson(self::URL.'/import', [])->status());
    }

    public function test_an_engine_too_old_for_the_key_is_named_as_waiting(): void
    {
        $this->fakeEngine(features: [], version: '2.4.1');

        // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:99 (new endpoint: the backup key has no legacy caller)
        $enabled = $this->actingAs($this->owner)->postJson(self::URL)->assertOk();

        $this->assertSame('waiting', $enabled->json('data.state'));
        $this->assertSame([1], $enabled->json('data.engines_waiting'));
        $this->assertSame('outdated', $enabled->json('data.engines.0.status'));
        $this->assertSame([], $this->keyCalls);
    }

    public function test_a_demo_panel_refuses_every_change_and_stores_nothing(): void
    {
        config(['client-area.demo_mode' => true]);

        foreach ([['POST', ''], ['POST', '/rotate'], ['POST', '/sync'], ['POST', '/import'], ['DELETE', '/keys/0000000000000000']] as [$method, $path]) {
            // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:99 (new endpoint: the backup key has no legacy caller)
            $response = $this->actingAs($this->owner)->json($method, self::URL.$path, ['key' => base64_encode(random_bytes(32))]);
            $this->assertSame(403, $response->status(), $method.' '.$path);
            $this->assertSame(__('client-area::demo.refused'), $response->json('message'));
        }
        $this->assertSame([], $this->keyCalls);
        $this->assertNull(app(BackupKeyVault::class)->currentFingerprint());
        // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:93 (new endpoint: the backup key has no legacy caller)
        $this->assertSame('off', $this->actingAs($this->owner)->getJson(self::URL)->json('data.state'));
    }

    public function test_the_state_and_the_safe_actions_are_tools_and_the_key_itself_is_out_of_every_keys_reach(): void
    {
        $catalogue = app(McpToolCatalogue::class);
        foreach ([ServerBackupKeyGetTool::class, ServerBackupKeyEnableTool::class, ServerBackupKeyRotateTool::class, ServerBackupKeySyncTool::class, ServerBackupKeyUsageTool::class] as $class) {
            $this->assertContains($class, ServerMcpTools::TOOLS);
            $this->assertSame($class, $catalogue->classOf($class::NAME));
        }
        // No tool runs the export, the import or the removal, and no REST key calls them.
        $routes = app(ClientAreaApiRoutes::class);
        foreach (['community.backup_key.export', 'community.backup_key.import', 'community.backup_key.forget'] as $name) {
            $this->assertArrayHasKey($name, $catalogue->excludedRoutes());
            $this->assertFalse($routes->offers(Route::getRoutes()->getByName($name)), $name);
            foreach ($catalogue->classes() as $class) {
                $this->assertNotSame($name, McpToolCatalogue::routeOf($class), $class);
            }
        }
        $this->assertTrue($routes->offers(Route::getRoutes()->getByName('community.backup_key.show')));

        $token = UserApiToken::query()->findOrFail(app(ApiKeys::class)->issue($this->owner, 'Claude', Abilities::build([Abilities::MCP]))['key']->id);

        $enabled = app(ServerBackupKeyEnableTool::class)->answer(new McpToolCall($this->owner, $token, []));
        $rotated = app(ServerBackupKeyRotateTool::class)->answer(new McpToolCall($this->owner, $token, []));
        $read = app(ServerBackupKeyGetTool::class)->answer(new McpToolCall($this->owner, $token, []));
        $synced = app(ServerBackupKeySyncTool::class)->answer(new McpToolCall($this->owner, $token, []));

        $this->assertSame('active', $enabled->data['data']['state']);
        $this->assertSame(app(BackupKeyVault::class)->currentFingerprint(), $read->data['data']['fingerprint']);
        $this->assertCount(2, $this->keptKeys());
        foreach ([$enabled, $rotated, $read, $synced] as $answer) {
            $this->assertHoldsNoKey((string) json_encode($answer->data));
        }
        // Whatever was logged of these calls names no key.
        $logged = (string) json_encode([ActivityLog::query()->get()->toArray(), ApiActivityLog::query()->get()->toArray()]);
        $this->assertHoldsNoKey($logged);
    }

    public function test_a_rest_key_reads_the_state_and_is_refused_the_export(): void
    {
        // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:99 (new endpoint: the backup key has no legacy caller)
        $this->actingAs($this->owner)->postJson(self::URL)->assertOk();
        auth()->logout();
        $this->flushHeaders();
        $secret = app(ApiKeys::class)->issue($this->owner, 'Script', Abilities::build([Abilities::API]))['plainText'];

        $state = $this->withToken($secret)->getJson(self::URL);
        $this->assertSame(200, $state->status());
        $this->assertSame('active', $state->json('data.state'));

        foreach (['/export', '/import'] as $path) {
            $response = $this->withToken($secret)->postJson(self::URL.$path, ['key' => base64_encode(random_bytes(32))]);
            $this->assertContains($response->status(), [401, 403, 404], $path);
            $this->assertHoldsNoKey((string) $response->getContent());
        }
        $this->assertCount(1, $this->keptKeys());
    }

    public function test_the_routes_are_a_404_outside_single_user_mode(): void
    {
        $this->bindMultiUserEdition([]);
        $client = $this->actingAs($this->owner);

        foreach ([['GET', ''], ['POST', ''], ['POST', '/rotate'], ['POST', '/sync'], ['POST', '/import'], ['DELETE', '/keys/x'], ['GET', '/keys/x/usage']] as [$method, $path]) {
            // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:93 (new endpoint: the backup key has no legacy caller)
            $client->json($method, self::URL.$path)->assertNotFound();
        }
        Http::assertNothingSent();
    }

    protected function otherEngineAnswer(HttpRequest $request, string $host, string $path): mixed
    {
        if ($path === '/api/projects/all') {
            // Engine: core/app/Http/Controllers/UserController.php:177 -> listAll (UserResource items)
            return Http::response(['data' => [$this->engineProject(10, 'shop')]]);
        }
        if ($path === '/api/projects/shop/backups') {
            // Engine: core/app/Http/Controllers/User/BackupController.php:54 -> index, each row core/app/Http/Resources/BackupResource.php:17-30
            return Http::response(['data' => $this->shopBackups]);
        }
        if ($path === '/api/backups/kept') {
            // Engine: core/app/Http/Controllers/KeptBackupController.php:47 -> index, each row core/app/Http/Resources/KeptBackupResource.php:16-22
            return Http::response(['data' => $this->keptBackups]);
        }

        // Defensive (not an Engine shape): a request no test expected is a test bug
        return Http::response(['message' => 'unexpected '.$request->method().' '.$path], 500);
    }

    /**
     * One backup as the Engine lists it, with `encryption` as given; `false`
     * leaves the field out, as an Engine before it does.
     *
     * @param  array<string, mixed>|false|null  $encryption
     * @return array<string, mixed>
     */
    private function engineBackup(int $id, string $username, array|false|null $encryption): array
    {
        // Engine: core/app/Http/Resources/BackupResource.php:17-30 (`encryption` from core/app/Lib/Backup/ManifestKey/RecordedEncryption.php:29)
        $row = ['id' => $id, 'username' => $username, 'container_id' => 3, 'kind' => 'manual', 'note' => null, 'contents' => ['files' => true, 'databases' => true], 'async_status' => ['backup' => 'completed'], 'error' => null, 'size_bytes' => 10, 'encryption' => $encryption, 'created_at' => '2026-12-01T08:00:00+00:00', 'updated_at' => '2026-12-01T08:00:00+00:00'];
        if ($encryption === false) {
            unset($row['encryption']);
        }

        return $row;
    }

    /**
     * The key set is read, changed and written back, so a change waits for the
     * one running and is refused with a 409 once it waited too long; nothing is
     * changed or sent then.
     */
    public function test_a_change_to_the_keys_waits_for_the_one_running_and_is_refused_after_waiting_too_long(): void
    {
        // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:99 (new endpoint: the backup key has no legacy caller)
        $enabled = $this->actingAs($this->owner)->postJson(self::URL)->assertOk();
        $sent = count($this->keysSentTo());
        config(['client-area.backup_key_change_wait' => 0]);
        $running = Cache::lock('client-area:backup-key:change', 60);
        $this->assertTrue($running->get());

        // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:105 (new endpoint: the backup key has no legacy caller)
        $rotated = $this->actingAs($this->owner)->postJson(self::URL.'/rotate');
        // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:117 (new endpoint: the backup key has no legacy caller)
        $imported = $this->actingAs($this->owner)->postJson(self::URL.'/import', ['key' => \PanelAlpha\ClientArea\BackupKey\BackupKey::generate()->encoded()]);

        $this->assertSame([409, 'backup_keys_busy'], [$rotated->status(), $rotated->json('code')]);
        $this->assertSame([409, 'backup_keys_busy'], [$imported->status(), $imported->json('code')]);
        $this->assertSame([$enabled->json('data.fingerprint')], array_keys(app(BackupKeyVault::class)->all()));
        $this->assertCount($sent, $this->keysSentTo());

        $running->release();
        // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:105 (new endpoint: the backup key has no legacy caller)
        $this->actingAs($this->owner)->postJson(self::URL.'/rotate')->assertOk();
        $this->assertCount(2, app(BackupKeyVault::class)->all());
    }

    /**
     * A recovery file whose earlier keys are not a list of keys, or of a
     * version this panel does not write, is refused as no key.
     */
    public function test_a_recovery_file_with_damaged_earlier_keys_or_another_version_is_refused(): void
    {
        $current = \PanelAlpha\ClientArea\BackupKey\BackupKey::generate()->encoded();
        $earlier = \PanelAlpha\ClientArea\BackupKey\BackupKey::generate()->encoded();
        $file = static fn (array $fields): string => (string) json_encode($fields + ['format' => 'panelalpha-backup-key', 'version' => 1, 'current' => ['key' => $current]]);

        foreach ([
            $file(['earlier' => 'oops']),
            $file(['earlier' => ['x']]),
            $file(['earlier' => ['a' => ['key' => $earlier]]]),
            $file(['version' => 2, 'earlier' => [['key' => $earlier]]]),
        ] as $pasted) {
            // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:117 (new endpoint: the backup key has no legacy caller)
            $response = $this->actingAs($this->owner)->postJson(self::URL.'/import', ['key' => $pasted]);
            $this->assertSame([422, 'backup_key_invalid'], [$response->status(), $response->json('code')], $pasted);
        }
        $this->assertSame([], app(BackupKeyVault::class)->all());

        // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:117 (new endpoint: the backup key has no legacy caller)
        $whole = $this->actingAs($this->owner)->postJson(self::URL.'/import', ['key' => $file(['earlier' => [['key' => $earlier, 'created_at' => null]]])])->assertOk();
        $this->assertCount(2, $whole->json('imported.added'));
    }

    /**
     * The removal dialog's count and the removal name the same keys: the
     * panel's, and an earlier key the server holds that the panel does not
     * (`unknown_keys`), which the removal takes off the server.
     */
    public function test_the_count_and_the_removal_of_a_key_agree_on_which_keys_exist(): void
    {
        // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:99 (new endpoint: the backup key has no legacy caller)
        $this->actingAs($this->owner)->postJson(self::URL)->assertOk();
        $serverOnly = '46a26e36779fa318';
        $this->engines['engine.example.com']['keys'][$serverOnly] = '2026-12-01T09:00:00Z';
        // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:111 (new endpoint: the backup key has no legacy caller)
        $synced = $this->actingAs($this->owner)->postJson(self::URL.'/sync')->assertOk();
        $this->assertSame([$serverOnly], $synced->json('data.engines.0.unknown_keys'));

        foreach (['GET' => '/usage', 'DELETE' => ''] as $method => $suffix) {
            // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:171 (new endpoint: the backup key has no legacy caller; the DELETE is line 123)
            $response = $this->actingAs($this->owner)->json($method, self::URL.'/keys/0000000000000000'.$suffix);
            $this->assertSame([404, 'backup_key_not_found'], [$response->status(), $response->json('code')], $method);
        }

        // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:171 (new endpoint: the backup key has no legacy caller)
        $usage = $this->actingAs($this->owner)->getJson(self::URL.'/keys/'.$serverOnly.'/usage');
        $this->assertSame([200, $serverOnly], [$usage->status(), $usage->json('data.fingerprint')]);
        // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:123 (new endpoint: the backup key has no legacy caller)
        $removed = $this->actingAs($this->owner)->deleteJson(self::URL.'/keys/'.$serverOnly);
        $this->assertSame([200, []], [$removed->status(), $removed->json('data.engines.0.unknown_keys')]);
        $this->assertArrayNotHasKey($serverOnly, $this->engines['engine.example.com']['keys']);
        $this->assertNotContains('unknown_keys', $removed->json('data.warnings'));
    }

    public function test_the_removal_dialog_counts_the_servers_own_backups_sealed_with_a_key_and_says_what_it_cannot_tell(): void
    {
        $this->engineLists('engine.example.com', 'backup_manifest_key', 'backup_key_reading_only', 'backup_keep_on_delete');
        $key = '3f9a1c0b77d2e4a6';
        $this->serversKeep($key, 'bbbbbbbbbbbbbbbb');
        $sealed = static fn (string $fingerprint, bool $readable = true): array => ['cipher' => 'xchacha20-poly1305-ietf', 'key_fingerprint' => $fingerprint, 'readable' => $readable];
        $this->shopBackups = [
            $this->engineBackup(11, 'shop', $sealed($key)),
            $this->engineBackup(12, 'shop', $sealed('aaaaaaaaaaaaaaaa')),
            // Plain, or no manifest.
            $this->engineBackup(13, 'shop', null),
            // Written before the Engine recorded it: plain or sealed with any key.
            $this->engineBackup(14, 'shop', ['recorded' => false]),
        ];
        // Engine: core/app/Http/Resources/KeptBackupResource.php:16-22 (the backup resource with what its project was)
        $this->keptBackups = [$this->engineBackup(20, 'gone', $sealed($key, false)) + ['project_username' => 'gone', 'project_deleted_at' => '2026-11-30T08:00:00+00:00', 'project_kind' => 'php_hosting', 'expires_at' => null]];

        // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:171 (new endpoint: the backup key has no legacy caller)
        $usage = $this->actingAs($this->owner)->getJson(self::URL.'/keys/'.$key.'/usage')->assertOk();

        $this->assertSame(['fingerprint' => $key, 'backups' => 2, 'backups_unknown' => 1, 'templates' => 0, 'stores' => 0, 'stores_unread' => 0, 'engines' => 1, 'engines_not_counted' => [], 'engines_unread' => []], $usage->json('data'));

        // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:171 (new endpoint: the backup key has no legacy caller)
        $other = $this->actingAs($this->owner)->getJson(self::URL.'/keys/bbbbbbbbbbbbbbbb/usage')->assertOk();
        $this->assertSame([0, 1], [$other->json('data.backups'), $other->json('data.backups_unknown')]);

        // The same through the MCP tool.
        $token = UserApiToken::query()->findOrFail(app(ApiKeys::class)->issue($this->owner, 'Claude', Abilities::build([Abilities::MCP]))['key']->id);
        $answer = app(ServerBackupKeyUsageTool::class)->answer(new McpToolCall($this->owner, $token, ['fingerprint' => $key]));
        $this->assertSame(2, $answer->data['data']['backups']);
        $this->assertSame(1, $answer->data['data']['backups_unknown']);
    }

    /**
     * An earlier key that still protects a backup is refused like the current one: removing it would leave the backup
     * unrestorable. Once nothing needs it, it is removed.
     */
    public function test_an_earlier_key_that_still_protects_a_backup_is_not_removed(): void
    {
        $this->engineLists('engine.example.com', 'backup_manifest_key', 'backup_key_reading_only');
        // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:99 (new endpoint: the backup key has no legacy caller)
        $earlier = (string) $this->actingAs($this->owner)->postJson(self::URL)->assertOk()->json('data.fingerprint');
        // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:105 (new endpoint: the backup key has no legacy caller)
        $this->actingAs($this->owner)->postJson(self::URL.'/rotate')->assertOk();
        $this->shopBackups = [$this->engineBackup(11, 'shop', ['cipher' => 'xchacha20-poly1305-ietf', 'key_fingerprint' => $earlier, 'readable' => true])];

        // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:123 (new endpoint: the backup key has no legacy caller)
        $refused = $this->actingAs($this->owner)->deleteJson(self::URL.'/keys/'.$earlier);

        $this->assertSame([422, 'backup_key_in_use'], [$refused->status(), $refused->json('code')]);
        $this->assertSame([__('client-area::backup_key.refusals.backup_key_in_use')], $refused->json('errors.fingerprint'));
        $this->assertTrue(app(BackupKeyVault::class)->holds($earlier));
        $this->assertArrayHasKey($earlier, $this->engines['engine.example.com']['keys']);

        $this->shopBackups = [];
        // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:123 (new endpoint: the backup key has no legacy caller)
        $removed = $this->actingAs($this->owner)->deleteJson(self::URL.'/keys/'.$earlier)->assertOk();
        $this->assertSame([], $removed->json('data.earlier'));
        $this->assertFalse(app(BackupKeyVault::class)->holds($earlier));
    }

    /**
     * What is no fingerprint is refused by the count as by the removal.
     *
     * @return array<string, array{string}>
     */
    public static function notFingerprints(): array
    {
        return [
            'a word' => ['doesnotexist'],
            'too short' => ['abc'],
            'upper case' => ['3F9A1C0B77D2E4A6'],
            'too long' => ['3f9a1c0b77d2e4a6ff'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('notFingerprints')]
    public function test_the_usage_of_what_is_no_fingerprint_is_a_404_without_a_count(string $fingerprint): void
    {
        $this->engineLists('engine.example.com', 'backup_manifest_key');

        $this->actingAs($this->owner)->getJson(self::URL.'/keys/'.$fingerprint.'/usage')
            ->assertNotFound()
            ->assertJsonPath('code', BackupKeyRefusal::KEY_NOT_FOUND);

        Http::assertNotSent(static fn ($request): bool => str_contains($request->url(), '/backups'));
    }

    public function test_a_server_that_does_not_say_how_its_backups_are_sealed_is_named_not_counted(): void
    {
        $this->engineLists('engine.example.com', 'backup_manifest_key');
        // An Engine before the field: its rows have no `encryption`.
        $this->shopBackups = [$this->engineBackup(11, 'shop', false), $this->engineBackup(12, 'shop', false)];
        $this->serversKeep('3f9a1c0b77d2e4a6');

        // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:171 (new endpoint: the backup key has no legacy caller)
        $usage = $this->actingAs($this->owner)->getJson(self::URL.'/keys/3f9a1c0b77d2e4a6/usage')->assertOk();

        $this->assertSame([0, 0, [1], []], [$usage->json('data.backups'), $usage->json('data.backups_unknown'), $usage->json('data.engines_not_counted'), $usage->json('data.engines_unread')]);
        // Without `backup_keep_on_delete` the kept list is not asked for.
        Http::assertNotSent(static fn (HttpRequest $request): bool => str_contains($request->url(), '/backups/kept'));

        // An Engine that cannot take a backup key sealed nothing and is not asked.
        $this->engineLists('engine.example.com');
        // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:171 (new endpoint: the backup key has no legacy caller)
        $none = $this->actingAs($this->owner)->getJson(self::URL.'/keys/3f9a1c0b77d2e4a6/usage')->assertOk();
        $this->assertSame([0, 0, [], []], [$none->json('data.backups'), $none->json('data.backups_unknown'), $none->json('data.engines_not_counted'), $none->json('data.engines_unread')]);
    }
}
