<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\Contracts\ApplicationRepository;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\NativeAnswer;
use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCall;
use PanelAlpha\ClientArea\UserApi\UserApiAccess;
use PanelAlpha\ClientArea\UserApi\UserApiRefusal;

/**
 * `project_push_diff`: list the database tables that differ between a project and its push target, the Engine's
 * `GET /projects/{username}/push/diff`.
 *
 * `target` is the project's pair: its staging, or for a staging its live
 * project, named by its id, domain or username. The Engine takes the pair's
 * Engine username, which no client answer carries for a staging, and any
 * other project of the Engine with the panel's token: the pair is resolved
 * here and only its username is sent. A token limited to some projects
 * needs the pair among them too.
 */
final class ProjectPushDiffTool extends EngineTool
{
    public const string NAME = 'project_push_diff';

    public const string TOOLSET = 'push-to-staging';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/projects/{username}/push/diff';

    public const array QUERY = [
        'target' => 'target',
    ];

    protected function call(McpToolCall $call): NativeAnswer
    {
        $target = trim(Payload::string($call->arguments['target'] ?? null));
        $pair = self::pairNamed($call, self::project($call), $target);
        if ($pair === null) {
            throw new UserApiRefusal(422, '`target` is not this project\'s staging or live project: pass the id, domain or username of the project it pushes to.');
        }
        if ($call->token !== null && ! UserApiAccess::reaches($call->token, (string) $pair->engine_username)) {
            throw UserApiRefusal::forbidden(UserApiAccess::OUT_OF_REACH);
        }

        return parent::call($call->withArguments(['target' => (string) $pair->engine_username] + $call->arguments));
    }

    /**
     * The project's staging or live project that `$target` names by id, domain or username.
     *
     * The pair is read through the repository, from the mirror as it is: the
     * user's projects include the stagings of their projects, so a project's
     * staging and a staging's live project are among them.
     */
    private static function pairNamed(McpToolCall $call, Application $project, string $target): ?Application
    {
        if ($target === '') {
            return null;
        }
        $pairs = app(ApplicationRepository::class)->forUser($call->user, false)
            ->filter(static fn (Application $pair): bool => $project->isStaging()
                ? (int) $pair->id === (int) $project->staging_of_id
                : $pair->staging_of_id !== null && (int) $pair->staging_of_id === (int) $project->id);
        foreach ($pairs as $pair) {
            if ($pair->engine_id !== $project->engine_id) {
                continue;
            }
            if ((string) $pair->id === $target
                || (string) $pair->engine_username === $target
                || ($pair->domain !== null && strcasecmp((string) $pair->domain, $target) === 0)) {
                return $pair;
            }
        }

        return null;
    }

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List the database tables that differ between a project and its push target',
            'description' => 'Compares the source project\'s database tables with the paired target\'s, mapping each source database onto the target prefix. Structure is `SHOW CREATE TABLE`; data is `CHECKSUM TABLE`. Only classic projects have copied databases, so a DinD or git project is refused. Read-only: nothing is copied. The names are the source project\'s, ready to send back as the `tables` of a push. Between WordPress sites a push writes the target\'s own address into the tables it copies, so a table that holds the site\'s address, such as `wp_options`, `wp_posts` or `wp_users`, keeps differing in data after it was pushed: that difference is the address, not a push still owed.',
            'inputSchema' => self::input([
                'target' => [
                    'type' => 'string',
                    'description' => 'The project it pushes to: its staging, or for a staging its live project, by id, domain or username.',
                ],
            ], [
                'target',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
