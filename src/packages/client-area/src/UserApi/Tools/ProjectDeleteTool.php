<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `project_delete`: a project, deleted as its page deletes it: the route's
 * privilege decides who may, as in the browser. The MCP call must carry
 * `confirm: true` ({@see McpTool::requiresConfirmation()}); the route then gets
 * the dialog's confirmation; the files and databases always go with the
 * project.
 */
final class ProjectDeleteTool extends RouteTool
{
    public const string NAME = 'project_delete';

    public const string ROUTE = 'client-area.projects.destroy';

    public const string TOOLSET = 'project-delete';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const array ACKNOWLEDGEMENTS = ['confirm'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Delete a project',
            'description' => 'Delete a project with its container, files and databases. It cannot be undone: ask the user first.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                ],
                'required' => ['name'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }

    protected static function input(array $fields): array
    {
        return array_fill_keys(self::ACKNOWLEDGEMENTS, true);
    }
}
