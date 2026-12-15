<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use PanelAlpha\EngineClient\EngineConnection;
use PanelAlpha\ClientArea\Hosting\SiteProtectionService;
use PanelAlpha\ClientArea\Http\Requests\Hosting\IpAccessRuleRequest;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\EngineClient\Contracts\EngineResolver;
use PanelAlpha\EngineClient\EngineFeatures;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * `/projects/{application}/site-protection`: a project's site
 * password and IP allow/deny rules, in every edition. The old panel had
 * neither, so the `CA:` citations point at the closest old call, the
 * Security page's SSL settings; the real caller is the new Client Area front.
 *
 * Contract:
 * - Engine: `PUT|DELETE /projects/{u}/password` (`password`, `site_username`
 *   only where `system/info` lists `site_password_username`), the state in the
 *   project resource's `details.password_protection` and
 *   `details.password_protection_username`; `GET /projects/{u}/ip-access`,
 *   `POST …/ip-access/rules`, `DELETE …/ip-access/rules/{id}` where it lists
 *   `site_ip_access`.
 * - The panel never answers the password, and refuses what an older Engine
 *   cannot do before asking it.
 */
final class SiteProtectionTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private function application(User $user): Application
    {
        return $this->syncedApplication($user, 'site1');
    }

    /**
     * @param  list<string>  $features
     */
    private function features(array $features): void
    {
        EngineFeatures::remember(app(EngineResolver::class)->forEngine(EngineConnection::DEFAULT_ID), ['version' => '2.5.0', 'features' => $features]);
    }

    /**
     * @param  list<array<string, mixed>>  $rules
     */
    private function fakeEngine(bool $protected = true, ?string $username = 'guest', array $rules = []): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/User/ProjectPasswordController.php:36 -> the project resource, details.password_protection
            'engine.example.com/api/projects/site1' => Http::response(['data' => $this->engineProject(10, 'site1', [
                'details' => ['password_protection' => $protected, 'password_protection_username' => $username],
            ])]),
            // Engine: core/app/Http/Controllers/User/ProjectPasswordController.php:36 -> set/remove, the project resource
            'engine.example.com/api/projects/site1/password' => Http::response(['data' => $this->engineProject(10, 'site1')]),
            // Engine: core/app/Http/Controllers/User/ProjectIpAccessController.php:38 -> {rules, enforced}
            'engine.example.com/api/projects/site1/ip-access' => Http::response(['data' => ['rules' => $rules, 'enforced' => true]]),
            // Engine: core/app/Http/Controllers/User/ProjectIpAccessController.php:73 -> the rule, 201
            'engine.example.com/api/projects/site1/ip-access/rules' => Http::response(['data' => self::rule('deny', TestNetwork::net('PUBLIC_2'))], 201),
            // Engine: core/app/Http/Controllers/User/ProjectIpAccessController.php:103 -> removed
            'engine.example.com/api/projects/site1/ip-access/rules/*' => Http::response(['success' => true]),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function rule(string $action, string $address): array
    {
        return ['id' => 'a1b2c3d4e5f60718', 'action' => $action, 'address' => $address, 'note' => 'office', 'created_at' => '2026-12-07T10:00:00Z'];
    }

    public function test_the_state_has_the_password_and_the_rules_and_never_the_password(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->features([EngineFeatures::SITE_IP_ACCESS, EngineFeatures::SITE_PASSWORD_USERNAME]);
        $this->fakeEngine(true, 'guest', [self::rule('allow', TestNetwork::public(7))]);

        // CA: src/frontend/client-area/src/entities/project/instance-logs.api.ts:143
        $this->actingAs($user)->getJson("/api/projects/{$application->id}/site-protection")
            ->assertOk()
            ->assertJsonPath('data.password', ['enabled' => true, 'username' => 'guest', 'username_supported' => true])
            ->assertJsonPath('data.ip_access.supported', true)
            ->assertJsonPath('data.ip_access.enforced', true)
            ->assertJsonPath('data.ip_access.rules', [[
                'id' => 'a1b2c3d4e5f60718', 'action' => 'allow', 'address' => TestNetwork::public(7), 'note' => 'office', 'created_at' => '2026-12-07T10:00:00Z',
            ]]);
    }

    public function test_an_older_engine_answers_without_rules_and_refuses_what_it_cannot_do(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->features([]);
        $this->fakeEngine(false, null);

        // CA: src/frontend/client-area/src/entities/project/instance-logs.api.ts:143
        $this->actingAs($user)->getJson("/api/projects/{$application->id}/site-protection")
            ->assertOk()
            ->assertJsonPath('data.password', ['enabled' => false, 'username' => null, 'username_supported' => false])
            ->assertJsonPath('data.ip_access', ['supported' => false, 'enforced' => null, 'rules' => []]);

        $this->actingAs($user)->putJson("/api/projects/{$application->id}/site-protection/password", ['password' => 's3cret', 'username' => 'guest'])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/projects/project/advanced/logs/LogsView.vue:534
            ->assertJsonPath('errors.username.0', SiteProtectionService::USERNAME_UNSUPPORTED);
        $this->actingAs($user)->postJson("/api/projects/{$application->id}/site-protection/ip-rules", ['action' => 'deny', 'address' => TestNetwork::public2(7)])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/projects/project/advanced/logs/LogsView.vue:534
            ->assertJsonPath('errors.address.0', SiteProtectionService::IP_ACCESS_UNSUPPORTED);

        Http::assertNotSent(static fn (HttpRequest $r): bool => in_array($r->method(), ['PUT', 'POST'], true));
        Http::assertNotSent(static fn (HttpRequest $r): bool => str_contains($r->url(), '/ip-access'));

        // Without a username an older Engine still takes the password.
        $this->actingAs($user)->putJson("/api/projects/{$application->id}/site-protection/password", ['password' => 's3cret'])
            ->assertOk();
        Http::assertSent(static fn (HttpRequest $r): bool => $r->method() === 'PUT' && $r['password'] === 's3cret' && ! isset($r['site_username']));
    }

    public function test_the_password_is_set_with_its_username_and_never_answered(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->features([EngineFeatures::SITE_PASSWORD_USERNAME]);
        $this->fakeEngine();

        $response = $this->actingAs($user)->putJson("/api/projects/{$application->id}/site-protection/password", ['password' => ' with spaces ', 'username' => 'guest'])
            ->assertOk()
            ->assertJsonPath('data.password.enabled', true);

        $this->assertStringNotContainsString('with spaces', (string) $response->getContent());
        // Spaces are part of the password: `password` is never trimmed.
        Http::assertSent(static fn (HttpRequest $r): bool => $r->method() === 'PUT'
            && str_ends_with($r->url(), '/projects/site1/password')
            && $r['password'] === ' with spaces '
            && $r['site_username'] === 'guest');

        $this->actingAs($user)->putJson("/api/projects/{$application->id}/site-protection/password", ['password' => 'x', 'username' => 'a:b'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('username');

        $this->actingAs($user)->deleteJson("/api/projects/{$application->id}/site-protection/password")->assertOk();
        Http::assertSent(static fn (HttpRequest $r): bool => $r->method() === 'DELETE' && str_ends_with($r->url(), '/projects/site1/password'));
    }

    public function test_ip_rules_are_added_and_removed(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->features([EngineFeatures::SITE_IP_ACCESS]);
        $this->fakeEngine();

        $this->actingAs($user)->postJson("/api/projects/{$application->id}/site-protection/ip-rules", ['action' => 'deny', 'address' => ' '.TestNetwork::net('PUBLIC_2').' ', 'note' => 'office'])
            ->assertCreated()
            ->assertJsonPath('data.ip_access.supported', true);
        Http::assertSent(static fn (HttpRequest $r): bool => $r->method() === 'POST'
            && str_ends_with($r->url(), '/projects/site1/ip-access/rules')
            && $r['action'] === 'deny' && $r['address'] === TestNetwork::net('PUBLIC_2') && $r['note'] === 'office');

        $this->actingAs($user)->deleteJson("/api/projects/{$application->id}/site-protection/ip-rules/a1b2c3d4e5f60718")->assertOk();
        Http::assertSent(static fn (HttpRequest $r): bool => $r->method() === 'DELETE' && str_ends_with($r->url(), '/projects/site1/ip-access/rules/a1b2c3d4e5f60718'));
    }

    public function test_an_address_that_is_no_ip_or_range_never_reaches_the_engine(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->features([EngineFeatures::SITE_IP_ACCESS]);
        $this->fakeEngine();

        foreach (['example.com', TestNetwork::public(7).'/33', '2001:db8::/129', TestNetwork::net('PUBLIC').'/1', '300.1.1.1'] as $address) {
            $this->actingAs($user)->postJson("/api/projects/{$application->id}/site-protection/ip-rules", ['action' => 'allow', 'address' => $address])
                ->assertStatus(422)
                ->assertJsonPath('errors.address.0', IpAccessRuleRequest::INVALID_ADDRESS);
        }
        $this->actingAs($user)->postJson("/api/projects/{$application->id}/site-protection/ip-rules", ['action' => 'block', 'address' => TestNetwork::public(7)])
            ->assertStatus(422)
            ->assertJsonValidationErrors('action');

        Http::assertNotSent(static fn (HttpRequest $r): bool => $r->method() === 'POST');
        $this->assertTrue(IpAccessRuleRequest::isAddress('2001:db8::/32'));
    }

    public function test_an_engine_refusal_of_a_rule_is_a_field_error(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->features([EngineFeatures::SITE_IP_ACCESS]);
        Http::fake([
            // Engine: core/app/System/Project/SiteIpAccess.php:81 -> a duplicate rule, 422 on address
            'engine.example.com/api/projects/site1/ip-access/rules' => Http::response([
                'message' => 'The project already has a deny rule for '.TestNetwork::public2(7).'.',
                'errors' => ['address' => ['The project already has a deny rule for '.TestNetwork::public2(7).'.']],
            ], 422),
        ]);

        $this->actingAs($user)->postJson("/api/projects/{$application->id}/site-protection/ip-rules", ['action' => 'deny', 'address' => TestNetwork::public2(7)])
            ->assertStatus(422)
            ->assertJsonPath('errors.address.0', 'The project already has a deny rule for '.TestNetwork::public2(7).'.');
    }

    public function test_it_needs_a_signed_in_user_and_a_visible_project(): void
    {
        $this->getJson('/api/projects/1/site-protection')->assertUnauthorized();

        $user = User::factory()->create();
        $this->application($user);
        $this->actingAs($user)->getJson('/api/projects/999999/site-protection')->assertNotFound();
    }

    public function test_the_writes_need_the_security_privilege(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->denyPrivilege('wordpress.manage_security');
        Http::fake();

        $this->actingAs($user)->putJson("/api/projects/{$application->id}/site-protection/password", ['password' => 'x'])->assertForbidden();
        $this->actingAs($user)->deleteJson("/api/projects/{$application->id}/site-protection/password")->assertForbidden();
        $this->actingAs($user)->postJson("/api/projects/{$application->id}/site-protection/ip-rules", ['action' => 'deny', 'address' => TestNetwork::public2(7)])->assertForbidden();
        $this->actingAs($user)->deleteJson("/api/projects/{$application->id}/site-protection/ip-rules/a1b2c3d4e5f60718")->assertForbidden();

        Http::assertNothingSent();
    }
}
