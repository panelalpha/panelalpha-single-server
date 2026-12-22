<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * Saving a MySQL user under the name it has changes nothing, but a user that
 * does not exist is a 404, as for every other change of it.
 */
final class MysqlUserRenameToItselfTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    #[TestWith(['site1_app', 'app', 200])]
    #[TestWith(['app', 'site1_app', 200])]
    #[TestWith(['ghost', 'ghost', 404])]
    public function test_a_user_saved_under_its_own_name_must_exist(string $user, string $name, int $status): void
    {
        $owner = User::factory()->create();
        $application = $this->syncedApplication($owner, 'site1', ['details' => ['mysql_prefix' => 'site1_']]);
        // Engine: core/app/Http/Controllers/User/Mysql/UserController.php:49 -> index
        Http::fake(['engine.example.com/api/projects/site1/mysql/users' => Http::response(['data' => [['user' => 'site1_app', 'databases' => []]]])]);

        $this->actingAs($owner)
            // CA: src/frontend/client-area/src/views/hosting/databases/databases.api.ts:77
            ->putJson("/api/server-accounts/{$application->id}/mysql/users/{$user}", ['name' => $name])
            ->assertStatus($status);

        Http::assertNotSent(fn ($request) => $request->method() === 'PUT');
    }
}
