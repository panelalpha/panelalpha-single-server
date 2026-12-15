<?php

namespace Tests\Feature\EngineClient;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PanelAlpha\EngineClient\Api\ProjectsApi;
use PanelAlpha\EngineClient\EngineClient;
use PanelAlpha\EngineClient\EngineConnection;
use PanelAlpha\EngineClient\EngineFeatures;
use PanelAlpha\EngineClient\EngineHealth;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * `EngineFeatures` decides per Engine connection which Engine calls the panel
 * makes (`GET system/info` `features`, Engine 2.3.0). Its answer is cached for
 * 600 s; a failed read must not fall back to "an older Engine" while that
 * Engine has answered before, because the fallback changes the request shape:
 * the creates and git attaches take the flat bodies, and a copy (a create with
 * a `project` source) is refused.
 *
 * Only the last features that Engine itself listed are used, so a downgrade
 * still wins at its next answer and an Engine never read successfully keeps
 * the old calls.
 *
 * @see Engine core/app/Http/Controllers/SystemController.php:46 (`info`), :55 (`features`)
 * @see Engine core/app/Lib/Host/ApiFeatures.php:19 (`ApiFeatures::ALL`)
 * @see Engine core/app/Lib/Project/ProjectCopier.php:50 (the 202 the copy answers)
 */
final class EngineFeaturesTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private function engine(): EngineClient
    {
        return new EngineClient(new EngineConnection(EngineConnection::DEFAULT_ID, self::ENGINE, '1|test-token'));
    }

    /**
     * A `system/info` hiccup after the 600 s cache lapsed: the Engine's own last
     * answer still decides the copy, so it stays a create with a `project`
     * source and never the synchronous clone.
     */
    public function test_a_failed_read_keeps_the_last_features_and_the_typed_copy(): void
    {
        $this->configureEngine();
        // The fixture recorded an Engine 2.2.0 (`remember([])`); read this one's answer.
        Cache::flush();

        // Engine: core/app/Http/Controllers/SystemController.php:46 -> info, :55 `features`
        Http::fake(['engine.example.com/api/system/info' => Http::sequence()
            // Engine: core/app/Http/Controllers/SystemController.php:55 -> a 2.3.0 lists the feature
            ->push(['data' => ['version' => '2.3.0', 'features' => [EngineFeatures::PROJECT_SOURCE]]])
            // Defensive (not an Engine shape): the Engine stops answering
            ->whenEmpty(Http::response(['message' => 'Service Unavailable'], 503)),
        ]);

        $this->assertTrue(EngineFeatures::supports($this->engine(), EngineFeatures::PROJECT_SOURCE));

        // The 600 s cache has lapsed: the next check reads `system/info` again,
        // which now fails.
        $this->travel(11)->minutes();

        $this->assertTrue(EngineFeatures::supports($this->engine(), EngineFeatures::PROJECT_SOURCE));

        // So the copy stays a create with a `project` source.
        $this->assertTrue((new ProjectsApi($this->engine()))->copiesAsCreate());
    }

    /**
     * An Engine this panel never read successfully has no last known good
     * answer: a failed read is still "no features", the pre-2.3.0 copy and the
     * flat create bodies.
     */
    public function test_an_engine_never_read_successfully_has_no_features(): void
    {
        $this->configureEngine();
        // Nothing was ever read from this Engine; the fixture's `remember([])` is not an answer.
        Cache::flush();

        // Engine: core/app/Http/Controllers/SystemController.php:46 -> info, failing
        Http::fake(['engine.example.com/api/system/info' => Http::response(['message' => 'Service Unavailable'], 503)]);

        $this->assertFalse(EngineFeatures::supports($this->engine(), EngineFeatures::PROJECT_SOURCE));

        // So the panel makes no copy there: the provisioner refuses it.
        $this->assertFalse((new ProjectsApi($this->engine()))->copiesAsCreate());
    }

    /**
     * An Engine that really drops the feature (a downgrade) loses it at its next
     * answer: the successful read overwrites the last known good one, so a later
     * failed read cannot bring the feature back.
     */
    public function test_a_later_answer_without_the_feature_wins(): void
    {
        $this->configureEngine();
        Cache::flush();

        // Engine: core/app/Http/Controllers/SystemController.php:46 -> info, :55 `features`
        Http::fake(['engine.example.com/api/system/info' => Http::sequence()
            // Engine: core/app/Http/Controllers/SystemController.php:55 -> a 2.3.0 lists the feature
            ->push(['data' => ['version' => '2.3.0', 'features' => [EngineFeatures::PROJECT_SOURCE]]])
            // Engine: core/app/Lib/Host/ApiFeatures.php:19 -> an Engine without the list has no features
            ->push(['data' => ['version' => '2.2.0']])
            // Defensive (not an Engine shape): the downgraded Engine stops answering
            ->whenEmpty(Http::response(['message' => 'Service Unavailable'], 503)),
        ]);

        $this->assertTrue(EngineFeatures::supports($this->engine(), EngineFeatures::PROJECT_SOURCE));

        $this->travel(11)->minutes();
        $this->assertFalse(EngineFeatures::supports($this->engine(), EngineFeatures::PROJECT_SOURCE));

        $this->travel(11)->minutes();
        $this->assertFalse(EngineFeatures::supports($this->engine(), EngineFeatures::PROJECT_SOURCE));
    }

    /**
     * @return array<string, array{string|null, bool}>
     */
    public static function versions(): array
    {
        return [
            'the release' => ['2.4.1', true],
            'a later patch' => ['2.4.2', true],
            'a later minor' => ['2.10.0', true],
            'a pre-release of it' => ['2.4.1-beta.1', true],
            'tagged with v' => ['v2.4.1', true],
            'the release before' => ['2.4.0', false],
            'an unreadable version' => ['develop', false],
            'no version' => [null, false],
        ];
    }

    /**
     * A change the Engine lists no feature for (the archive deploy's `mode`,
     * Engine 2.4.1) is decided by the version of the same `system/info`, read
     * once and cached with the features.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('versions')]
    public function test_the_version_decides_a_change_without_a_feature(?string $version, bool $atLeast): void
    {
        $this->configureEngine();
        Cache::flush();

        // Engine: core/app/Http/Controllers/SystemController.php:60 -> info `version`
        Http::fake(['engine.example.com/api/system/info' => Http::response(['data' => ['version' => $version, 'features' => [EngineFeatures::PROJECT_SOURCE]]])]);

        $this->assertSame($atLeast, EngineFeatures::versionAtLeast($this->engine(), EngineFeatures::ARCHIVE_IMPORT_MODE_SINCE));
        $this->assertTrue(EngineFeatures::supports($this->engine(), EngineFeatures::PROJECT_SOURCE));
        Http::assertSentCount(1);
    }

    /**
     * An answer cached before the version was kept has only `features`: the
     * next check reads the Engine again instead of taking it for an older one.
     */
    public function test_an_answer_cached_without_the_version_is_read_again(): void
    {
        $this->configureEngine();
        Cache::flush();
        Cache::put('engine-client:features:'.EngineConnection::DEFAULT_ID.':'.md5(self::ENGINE), ['features' => [EngineFeatures::PROJECT_SOURCE]], 600);

        // Engine: core/app/Http/Controllers/SystemController.php:60 -> info `version`
        Http::fake(['engine.example.com/api/system/info' => Http::response(['data' => ['version' => '2.4.1', 'features' => [EngineFeatures::PROJECT_SOURCE]]])]);

        $this->assertSame('2.4.1', EngineFeatures::version($this->engine()));
        $this->assertSame('2.4.1', EngineFeatures::version($this->engine()));
        Http::assertSentCount(1);
    }

    /**
     * An Engine that cannot be reached (connect error or timeout) is asked once a
     * minute, not on every check, so a page that checks it per row does not wait
     * out the client timeout each time. The last known good answer stands.
     */
    public function test_an_unreachable_engine_is_asked_once_a_minute(): void
    {
        $this->configureEngine();
        Cache::flush();

        // Every read is counted here: Laravel records only answered requests,
        // so `Http::assertSentCount()` never sees a failed connection.
        $asked = 0;
        // Engine: core/app/Http/Controllers/SystemController.php:46 -> info, :55 `features`
        Http::fake(['engine.example.com/api/system/info' => static function (ClientRequest $request) use (&$asked) {
            return ++$asked === 1
                // Engine: core/app/Http/Controllers/SystemController.php:55 -> a 2.3.0 lists the feature
                ? Http::response(['data' => ['version' => '2.3.0', 'features' => [EngineFeatures::PROJECT_SOURCE]]])
                // Defensive (not an Engine shape): the Engine host stops answering at all
                : Http::failedConnection()($request);
        }]);

        $this->assertTrue(EngineFeatures::supports($this->engine(), EngineFeatures::PROJECT_SOURCE));
        $this->travel(11)->minutes();

        for ($i = 0; $i < 6; $i++) {
            $this->assertTrue(EngineFeatures::supports($this->engine(), EngineFeatures::PROJECT_SOURCE));
        }
        // The answer and one failed read: the other five checks did not wait on the dead Engine.
        $this->assertSame(2, $asked);

        // A minute later it is asked again.
        $this->travel(61)->seconds();
        $this->assertTrue(EngineFeatures::supports($this->engine(), EngineFeatures::PROJECT_SOURCE));
        $this->assertSame(3, $asked);
    }

    /**
     * An Engine the circuit breaker holds as down (its last call could not
     * connect) is not asked for its features at all: the last known good answer
     * stands, and an Engine never read has none.
     */
    public function test_an_engine_the_breaker_holds_down_is_not_asked(): void
    {
        $this->configureEngine();
        Cache::flush();

        $asked = 0;
        // Engine: core/app/Http/Controllers/SystemController.php:55 -> a 2.3.0 lists the feature
        Http::fake(['engine.example.com/api/system/info' => static function () use (&$asked) {
            $asked++;

            // Engine: core/app/Http/Controllers/SystemController.php:55 -> a 2.3.0 lists the feature
            return Http::response(['data' => ['version' => '2.3.0', 'features' => [EngineFeatures::PROJECT_SOURCE]]]);
        }]);

        app(EngineHealth::class)->open(EngineConnection::DEFAULT_ID);
        $this->assertFalse(EngineFeatures::supports($this->engine(), EngineFeatures::PROJECT_SOURCE));
        $this->assertSame(0, $asked);

        app(EngineHealth::class)->close(EngineConnection::DEFAULT_ID);
        $this->assertTrue(EngineFeatures::supports($this->engine(), EngineFeatures::PROJECT_SOURCE));
        $this->assertSame(1, $asked);

        // The cached answer lapsed while the Engine went down: its last answer stands, unasked.
        $this->travel(11)->minutes();
        app(EngineHealth::class)->open(EngineConnection::DEFAULT_ID);
        $this->assertTrue(EngineFeatures::supports($this->engine(), EngineFeatures::PROJECT_SOURCE));
        $this->assertSame(1, $asked);
    }

    /**
     * An Engine that answers, even with an error, is not an unreachable one:
     * the next check asks it again.
     */
    public function test_an_engine_answering_an_error_is_asked_again(): void
    {
        $this->configureEngine();
        Cache::flush();

        // Defensive (not an Engine shape): the Engine answers 503
        Http::fake(['engine.example.com/api/system/info' => Http::response(['message' => 'Service Unavailable'], 503)]);

        $this->assertFalse(EngineFeatures::supports($this->engine(), EngineFeatures::PROJECT_SOURCE));
        $this->assertFalse(EngineFeatures::supports($this->engine(), EngineFeatures::PROJECT_SOURCE));
        Http::assertSentCount(2);
    }
}
