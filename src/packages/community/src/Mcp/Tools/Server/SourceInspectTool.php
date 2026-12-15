<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `source_inspect`: the Engine's
 * `POST /source/inspect`, on the panel's own server.
 */
final class SourceInspectTool extends AccountEngineTool
{
    public const string NAME = 'source_inspect';

    public const string TOOLSET = 'server';

    public const string METHOD = 'POST';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/source/inspect';

    public const array BODY = [
        'source' => 'source',
        'type' => 'type',
        'branch' => 'branch',
        'subdirectory' => 'subdirectory',
        'git_token' => 'git_token',
        'recipe' => 'recipe',
        'stages' => 'stages',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Inspect an application source and report its stack, ports and services',
            'description' => 'Detects what an application is without deploying it. The source may be a Git repository URL or the username of an existing project (its files under the account home directory); a directory on this server is refused. A Git source is cloned shallow without file contents, and only the files detection reads are fetched; a public github.com repository that git refuses is read from its file list instead, and one that cannot be read either way (submodules, a manifest over 1 MB) is cloned shallow in full. Each goes into a temporary directory that is removed again, and `source.method` says which (`partial`, `tree` or `clone`). `application.verdict` is what a deploy would serve: `deployable`; `no_start_command`, which deploys but whose package.json says nothing about starting a server; `placeholder`, only the "Project not configured" page; or `not_deployable`. `application.deployable` is false for the last two, with the reason in `application.issue`; a port nothing names is `ports.issue`. Each is a finding (`code`, `message`, its facts) with the `hints` that act on it. `plan` is the plan a deploy of these files starts from: recipe, package manager, build path, serve mode, output folder, start command, port and workload, the same object the deploy log compares its outcome with. `workload.suggested` is `worker` for a project that names no port and depends on a bot or queue library (discord.js, telegraf, bullmq, celery, sidekiq...) with no web framework: a suggestion only, never applied; `workload.declared` is what its panelalpha.yaml says. Values from .env files are never returned - only the variable names. A project username returns the same report as GET /projects/{username}/inspect, including the `deployment` snapshot its last deploy froze and the `drift` between that and the files on disk - so a caller that already has a username does not need the other endpoint. A token limited to some projects may name only those as a project source.',
            'inputSchema' => self::input([
                'source' => [
                    'description' => 'Repository URL (the scheme may be left out), or the username of an existing project. Example: github.com/owner/repo.',
                    'type' => 'string',
                ],
                'type' => [
                    'description' => 'How to read `source`. Detected from its shape when omitted. `path` is not accepted: inspecting an arbitrary server directory is not exposed over the API. One of: git, project.',
                    'type' => 'string',
                ],
                'branch' => [
                    'description' => 'Git branch to inspect.',
                    'type' => 'string',
                ],
                'subdirectory' => [
                    'description' => 'Inspect this directory inside the source instead of its root. For a project the source root is the account home directory, so this is a path under /home/<username> such as "project/apps/api" or "public_html".',
                    'type' => 'string',
                ],
                'git_token' => [
                    'description' => 'Access token for a private HTTPS repository. A `vault:<key>` of a `global` vault entry is accepted here in place of the literal token. A `project` entry is accepted while no project owns it yet, and inspecting does not assign it; one a project owns is refused. Omitted, the clone is anonymous.',
                    'type' => 'string',
                ],
                'recipe' => [
                    'description' => 'Preview the deploy this recipe would produce instead of the one detection picks. Takes an id from `application.candidates` in a previous inspection, and is the same field the deploy endpoints accept - so what this previews is what deploying with it executes. An id this engine does not ship comes back as `application.issue` rather than an error. Example: php.',
                    'type' => 'string',
                ],
                'stages' => [
                    'description' => 'Preview a deploy that overrides stages: the same `stages` payload the deploy endpoints take, reported here without deploying anything. A stage named replaces that stage in the returned plan; one left out keeps the platform defaults. Each command in `application.stages` says where it came from in `source`: manifest, app_config or request.',
                    'type' => 'object',
                ],
            ], [
                'source',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
