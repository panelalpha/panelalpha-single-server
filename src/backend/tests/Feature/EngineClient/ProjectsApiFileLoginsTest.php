<?php

namespace Tests\Feature\EngineClient;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PanelAlpha\EngineClient\Api\ProjectsApi;
use PanelAlpha\EngineClient\EngineClient;
use PanelAlpha\EngineClient\EngineConnection;
use PanelAlpha\EngineClient\EngineFeatures;
use PanelAlpha\EngineClient\EngineProject;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A project's FTP and SFTP logins off and on while its sites keep running
 * (`PUT /projects/{u}/file-logins/disable|enable`), so an archived client's
 * FTP and SFTP accounts stop logging in.
 * Only an Engine that lists `project_file_logins` has the routes.
 */
final class ProjectsApiFileLoginsTest extends TestCase
{
    use EngineFixtures;

    private function engine(): EngineClient
    {
        return new EngineClient(new EngineConnection(EngineConnection::DEFAULT_ID, self::ENGINE, '1|test-token'));
    }

    public function test_the_file_logins_go_off_and_on(): void
    {
        /** @var list<string> $calls */
        $calls = [];
        Http::fake(function (Request $request) use (&$calls) {
            $calls[] = $request->method().' '.$request->url();

            // Engine: core/app/Http/Resources/UserResource.php:26 -> toArray, the project beside `file_logins`
            return Http::response(['data' => $this->engineProject(10, 'site1'), 'file_logins' => str_ends_with($request->url(), '/disable') ? 'off' : 'on']);
        });
        $api = new ProjectsApi($this->engine());

        $this->assertSame('site1', $api->disableFileLogins(new EngineProject(1, 'site1'))['username']);
        // A protected project's logins go off too: the archive is the panel's, not the project's.
        $this->assertSame('site1', $api->enableFileLogins(new EngineProject(1, 'site1', protected: true))['username']);

        $this->assertSame([
            'PUT '.self::ENGINE.'/projects/site1/file-logins/disable',
            'PUT '.self::ENGINE.'/projects/site1/file-logins/enable',
        ], $calls);
    }

    public function test_a_service_the_engine_could_not_tell_is_an_engine_failure(): void
    {
        Http::fake(static function () {
            // Engine: core/app/System/Project/FileLogins.php:54 -> apply, a service not reached (503)
            return Http::response(['message' => 'The switch is saved, but its FTP and SFTP logins could not be changed to match.', 'file_logins' => 'off'], 503);
        });

        $this->expectException(EngineRequestException::class);
        (new ProjectsApi($this->engine()))->disableFileLogins(new EngineProject(1, 'site1'));
    }

    public function test_only_an_engine_that_lists_the_feature_switches_file_logins(): void
    {
        $engine = $this->engine();
        $api = new ProjectsApi($engine);

        EngineFeatures::remember($engine, ['version' => '2.5.0', 'features' => []]);
        $this->assertFalse($api->switchesFileLogins());

        EngineFeatures::remember($engine, ['version' => '2.5.1', 'features' => ['project_file_logins']]);
        $this->assertTrue($api->switchesFileLogins());
    }
}
