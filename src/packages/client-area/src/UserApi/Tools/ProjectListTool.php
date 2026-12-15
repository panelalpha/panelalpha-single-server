<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

use PanelAlpha\ClientArea\Support\Payload;

/**
 * `project_list`: the user's projects on every server, as the Client Area's
 * project list answers them, each cut to what a caller needs to pick one: a
 * full row is the project page's. A staging copy is a row of its own, beside
 * its project.
 */
final class ProjectListTool extends RouteTool
{
    public const string NAME = 'project_list';

    public const string ROUTE = 'client-area.projects.index';

    public const string TOOLSET = 'projects';

    public const string SCOPE = self::ACCOUNT;

    public const string SUMMARY = 'List your projects on every server';

    public const bool LISTED = true;

    public const array FIELDS = ['search_term' => 'search'];

    /** The list's largest page, which a call gets unless it asks for less. */
    private const int PAGE_SIZE = 100;

    /** The keys of a row the tool answers. */
    private const array KEYS = ['id', 'name', 'domain', 'url', 'status', 'type', 'service_id', 'owned', 'labels'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List your projects',
            'description' => 'List your projects on every server: each with its `username` (pass it as `name` to the other tools), site name, domain, status, type and `service_id`; a staging copy names the project it copies in `staging_of`. Pages of up to 100 projects; `meta.total` counts them all.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'search' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Only the projects whose name or domain contains this.'],
                    'page' => ['type' => 'integer', 'minimum' => 1, 'description' => 'The page, from 1.'],
                    'per_page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::PAGE_SIZE, 'description' => 'Projects a page; 100 when left out.'],
                ],
            ],
            'annotations' => self::annotations(),
        ];
    }

    protected static function input(array $fields): array
    {
        return $fields + ['per_page' => self::PAGE_SIZE];
    }

    protected static function output(array $data): array
    {
        $rows = [];
        foreach (Payload::objects($data['data'] ?? null) as $project) {
            $rows[] = self::summary($project);
            foreach (Payload::objects($project['staging_apps'] ?? null) as $staging) {
                $rows[] = self::summary($staging) + ['staging_of' => self::username($project)];
            }
        }

        return ['data' => $rows, 'meta' => Payload::object($data['meta'] ?? null)];
    }

    /**
     * @param  array<string, mixed>  $project
     * @return array<string, mixed>
     */
    private static function summary(array $project): array
    {
        return ['username' => self::username($project), ...array_intersect_key($project, array_flip(self::KEYS))];
    }

    /**
     * @param  array<string, mixed>  $project
     */
    private static function username(array $project): ?string
    {
        return Payload::nullableString(Payload::object($project['server_account_details'] ?? null)['username'] ?? null);
    }
}
