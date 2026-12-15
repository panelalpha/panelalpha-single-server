<?php

namespace Tests\Feature\Community;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ApiKeys\ApiKey;
use PanelAlpha\ClientArea\Models\UserApiToken;
use PanelAlpha\ClientArea\UserApi\UserApiTokens;
use Tests\TestCase;

/**
 * The most keys of a kind a user may hold ({@see UserApiTokens::MAX_PER_KIND}):
 * a create counts and writes its key while the user's other creates of the
 * kind wait, so parallel creates cannot pass the cap.
 */
final class UserApiTokenCapRaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_create_that_counts_while_another_writes_the_last_place_does_not_pass_the_cap(): void
    {
        Cache::flush();
        $owner = User::factory()->create();
        $tokens = app(UserApiTokens::class);
        for ($i = 1; $i < UserApiTokens::MAX_PER_KIND; $i++) {
            $tokens->create($owner, 'rest', 'k'.$i, null, null);
        }

        // A parallel request counts while the last place's key is being written: the second create
        // starts from inside the first one's insert, before its row is there.
        $parallel = null;
        Event::listen('eloquent.creating: *', static function (string $event, array $models) use (&$parallel, $tokens, $owner): void {
            if ($parallel !== null || ! ($models[0] ?? null) instanceof ApiKey) {
                return;
            }
            $parallel = 'started';
            try {
                $tokens->create($owner, 'rest', 'parallel', null, null);
                $parallel = 'created';
            } catch (ValidationException $e) {
                $parallel = $e->errors()['name'][0] ?? 'refused';
            }
        });

        $tokens->create($owner, 'rest', 'k'.UserApiTokens::MAX_PER_KIND, null, null);

        $this->assertSame(UserApiTokens::MAX_PER_KIND, UserApiToken::query()->ofUser($owner->getKey())->ofKind('rest')->whereNull('revoked_at')->count());
        $this->assertNotSame('created', $parallel);
    }
}
