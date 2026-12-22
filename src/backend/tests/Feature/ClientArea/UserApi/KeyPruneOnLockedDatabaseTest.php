<?php

namespace Tests\Feature\ClientArea\UserApi;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\UserApiToken;
use PanelAlpha\ClientArea\Projects\MirrorRow;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use PanelAlpha\ClientArea\UserApi\UserApiTokens;
use RuntimeException;
use Tests\TestCase;

/**
 * A deleted project leaves the key limits after the Engine has deleted it, so
 * a key that cannot be saved (a locked database) never fails the delete: it is
 * tried again, and one that still fails is reported and left to the next prune.
 */
final class KeyPruneOnLockedDatabaseTest extends TestCase
{
    use RefreshDatabase;

    private Application $shop;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        // The Connect AI scope sync is queued on the same event; it calls the Engine.
        Queue::fake();
        Exceptions::fake();
        $owner = User::factory()->create();
        $this->shop = Application::query()->create(['engine_id' => 1, 'engine_username' => 'shop', 'status' => 'active']);
        Application::query()->create(['engine_id' => 1, 'engine_username' => 'blog', 'status' => 'active']);
        app(UserApiTokens::class)->create($owner, UserApiKind::REST, 'shop-and-blog', null, null, ['shop', 'blog']);
    }

    public function test_a_key_that_is_locked_once_is_pruned_on_the_next_try(): void
    {
        $this->lockKeySaves(1);

        MirrorRow::forget($this->shop);

        $this->assertSame(['blog'], UserApiToken::query()->sole()->projects);
        Exceptions::assertNothingReported();
    }

    public function test_a_key_that_stays_locked_is_reported_and_the_delete_goes_on(): void
    {
        $this->lockKeySaves(PHP_INT_MAX);

        MirrorRow::forget($this->shop);

        $this->assertSame(['shop', 'blog'], UserApiToken::query()->sole()->projects);
        Exceptions::assertReported(static fn (RuntimeException $e): bool => $e->getMessage() === 'database is locked');
    }

    /** The next `$times` saves of a key fail as a locked database does. */
    private function lockKeySaves(int $times): void
    {
        UserApiToken::saving(static function () use (&$times): void {
            if ($times-- > 0) {
                throw new RuntimeException('database is locked');
            }
        });
    }
}
