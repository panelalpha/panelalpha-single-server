<?php

namespace Tests\Feature\EngineClient;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PanelAlpha\EngineClient\Api\BackupsApi;
use PanelAlpha\EngineClient\EngineClient;
use PanelAlpha\EngineClient\EngineConnection;
use PanelAlpha\EngineClient\EngineProject;
use PanelAlpha\EngineClient\Events\EngineCallFailed;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineUnavailableException;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * `BackupsApi::listMany()`: the Engine lists backups per project only, so
 * many projects are read a few at a time, each with the answer or the failure
 * a single read gives.
 */
final class ParallelReadsTest extends TestCase
{
    use EngineFixtures;

    public function test_every_project_gets_its_own_answer_or_failure(): void
    {
        Event::fake([EngineCallFailed::class]);
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            $username = explode('/', (string) parse_url($request->url(), PHP_URL_PATH))[3];

            return $username === 'site3'
                // Engine: core/app/Http/Controllers/User/BackupController.php:62 -> projectOr404()
                ? Http::response(['message' => 'Project not found'], 404)
                // Engine: core/app/Http/Controllers/User/BackupController.php:54 -> index
                : Http::response(['data' => [['id' => (int) substr($username, 4)]]]);
        });

        $lists = $this->api()->listMany($this->projects(8));

        $this->assertSame(range(1, 8), array_keys($lists));
        $this->assertInstanceOf(EngineRequestException::class, $lists[3]);
        $this->assertSame(404, $lists[3]->engineStatus);
        unset($lists[3]);
        $this->assertSame([1, 2, 4, 5, 6, 7, 8], array_map(static fn (array $list): int => $list[0]['id'], array_values($lists)));
        Http::assertSentCount(8);
        Http::assertSent(static fn (Request $request): bool => $request->method() === 'GET'
            && $request->url() === self::ENGINE.'/projects/site8/backups'
            && $request->hasHeader('Authorization', 'Bearer 1|test-token'));
        Event::assertDispatchedTimes(EngineCallFailed::class, 1);
    }

    public function test_a_server_that_does_not_answer_is_not_asked_for_the_other_projects(): void
    {
        $asked = 0;
        Http::fake(function () use (&$asked): never {
            $asked++;
            throw new ConnectionException('Connection timed out');
        });

        $lists = $this->api()->listMany($this->projects(40));

        $this->assertCount(40, $lists);
        $this->assertContainsOnlyInstancesOf(EngineUnavailableException::class, $lists);
        $this->assertLessThanOrEqual(EngineClient::PARALLEL_READS, $asked);
    }

    private function api(): BackupsApi
    {
        return new BackupsApi(new EngineClient(new EngineConnection(EngineConnection::DEFAULT_ID, self::ENGINE, '1|test-token')));
    }

    /**
     * @return array<int, EngineProject>
     */
    private function projects(int $count): array
    {
        $projects = [];
        foreach (range(1, $count) as $i) {
            $projects[$i] = new EngineProject(EngineConnection::DEFAULT_ID, "site{$i}");
        }

        return $projects;
    }
}
