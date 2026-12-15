<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `onboarding_theme_list`: WordPress.org themes a new install can take.
 */
final class OnboardingThemeListTool extends RouteTool
{
    public const string NAME = 'onboarding_theme_list';

    public const string ROUTE = 'client-area.projects.onboarding.themes';

    public const string TOOLSET = 'projects';

    public const string SCOPE = self::ACCOUNT;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List themes for a new site',
            'description' => 'List WordPress.org themes wp_install can take, a page at a time.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'search_term' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Words to look for.'],
                    'browse' => ['type' => 'string', 'description' => 'A list of WordPress.org, for example `popular`.'],
                    'tags' => ['type' => 'string', 'description' => 'Tags, comma-separated.'],
                    'page' => ['type' => 'integer', 'minimum' => 1, 'description' => 'The page, from 1.'],
                    'per_page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'description' => 'Themes per page, at most 100.'],
                    'service_id' => ['type' => 'integer', 'description' => 'Only themes the service allows.'],
                ],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
