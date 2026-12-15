<?php

namespace Tests\Feature\ApiKeys;

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PanelAlpha\ApiKeys\Abilities;
use PanelAlpha\ApiKeys\ApiKeys;
use PanelAlpha\ApiKeys\ApiKeysServiceProvider;
use PanelAlpha\ClientArea\ClientAreaServiceProvider;
use PanelAlpha\ClientArea\Models\McpToken;
use ReflectionClass;
use Tests\TestCase;

/**
 * The keys' IP allowlists: a nullable JSON `allowed_ips` on Sanctum's
 * `personal_access_tokens` (the key kit's migration, with `revoked_at`) and
 * on the Connect AI `mcp_tokens`. Down takes the list out with its values, up
 * puts it back empty; the rows stay.
 */
class AllowedIpsMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_up_adds_a_nullable_list_down_takes_it_out_and_the_rows_stay(): void
    {
        $user = User::factory()->create();
        $key = app(ApiKeys::class)->issue($user, 'CI', Abilities::build([Abilities::API]))['key'];
        $connectAi = McpToken::query()->create(['user_id' => $user->id, 'engine_id' => 1, 'engine_token_id' => 6, 'name' => 'Claude']);
        $this->assertNull($key->refresh()->allowed_ips);

        $key->forceFill(['allowed_ips' => ['2001:db8::/32']])->save();
        $connectAi->forceFill(['allowed_ips' => ['2001:db8::1']])->save();
        $this->assertSame(['2001:db8::/32'], $key->refresh()->allowed_ips);

        $migrations = [
            [$this->migration(ApiKeysServiceProvider::class, '2026_11_29_100000_add_revoked_at_and_allowed_ips_to_personal_access_tokens'), 'personal_access_tokens'],
            [$this->migration(ClientAreaServiceProvider::class, '2026_11_25_300001_add_allowed_ips_to_mcp_tokens_table'), 'mcp_tokens'],
        ];
        foreach ($migrations as [$migration, $table]) {
            $migration->down();
            $this->assertFalse(Schema::hasColumn($table, 'allowed_ips'));
            $migration->up();
            $this->assertTrue(Schema::hasColumn($table, 'allowed_ips'));
        }
        // The key kit's `revoked_at` is kept by its down: an application may have had it before.
        $this->assertTrue(Schema::hasColumn('personal_access_tokens', 'revoked_at'));

        $this->assertNull($key->refresh()->allowed_ips);
        $this->assertNull($connectAi->refresh()->allowed_ips);
        $this->assertSame('CI', $key->name);
        $this->assertSame('Claude', $connectAi->name);
    }

    public function test_the_list_is_never_serialised_with_a_key(): void
    {
        $user = User::factory()->create();
        $key = app(ApiKeys::class)->issue($user, 'CI', Abilities::build([Abilities::API]), null, ['2001:db8::/32'])['key'];
        $connectAi = McpToken::query()->create(['user_id' => $user->id, 'engine_id' => 1, 'engine_token_id' => 6, 'name' => 'Claude', 'allowed_ips' => ['2001:db8::1']]);

        $this->assertArrayNotHasKey('allowed_ips', $key->toArray());
        $this->assertArrayNotHasKey('token', $key->toArray());
        $this->assertArrayNotHasKey('allowed_ips', $connectAi->toArray());
    }

    /**
     * @param  class-string  $provider
     */
    private function migration(string $provider, string $name): Migration
    {
        $file = (new ReflectionClass($provider))->getFileName();
        $this->assertIsString($file);
        $migration = require dirname($file, 2).'/database/migrations/'.$name.'.php';
        $this->assertInstanceOf(Migration::class, $migration);

        return $migration;
    }
}
