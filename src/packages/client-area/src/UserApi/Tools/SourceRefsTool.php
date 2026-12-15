<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `source_refs`: the branches of a git repository.
 */
final class SourceRefsTool extends RouteTool
{
    public const string NAME = 'source_refs';

    public const string ROUTE = 'client-area.projects.git_branches';

    public const string TOOLSET = 'projects';

    public const string METHOD = 'POST';

    public const string SCOPE = self::ACCOUNT;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List a repository\'s branches',
            'description' => 'List the branches of a git repository, before a new project deploys one.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'repo_url' => ['type' => 'string', 'maxLength' => 2048, 'description' => 'The repository\'s URL, HTTPS or SSH.'],
                    'token' => ['type' => 'string', 'description' => 'An access token for a private HTTPS repository.'],
                ],
                'required' => ['repo_url'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
