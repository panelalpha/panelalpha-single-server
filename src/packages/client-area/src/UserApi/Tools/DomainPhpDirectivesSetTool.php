<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

use PanelAlpha\ClientArea\Support\Payload;

/**
 * `domain_php_directives_set`: PHP settings (php.ini directives) of one of a
 * project's domains, set as the Client Area's PHP page sets them.
 */
final class DomainPhpDirectivesSetTool extends RouteTool
{
    public const string NAME = 'domain_php_directives_set';

    public const string ROUTE = 'client-area.hosting.domains.php_settings.update';

    public const string TOOLSET = 'domainphp';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    /** One directive row, as the tool takes it and the route reads it. */
    private const array ROW = ['type' => 'object', 'properties' => ['directive' => ['type' => 'string', 'maxLength' => 255], 'value' => ['type' => 'string', 'maxLength' => 4096]], 'required' => ['directive']];

    /**
     * The Client Area route guards the directives with
     * `hosting.manage_php_settings`, not the PHP version's privilege the
     * toolset's other writes need, so a plan may allow one without the other.
     */
    public static function area(): string
    {
        return 'php-settings';
    }

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Change a domain\'s PHP settings',
            'description' => 'Set PHP settings (php.ini directives) of one of a project\'s domains, for example `memory_limit` to `256M`.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'domain' => ['type' => 'string', 'description' => 'The domain, for example `shop.example.com`, as domain_list answers it.'],
                    'settings' => ['type' => 'array', 'description' => 'The directives to set.', 'items' => self::ROW],
                ],
                'required' => ['name', 'domain', 'settings'],
            ],
            'annotations' => self::annotations(),
        ];
    }

    /**
     * The route takes the directive rows as the whole body.
     */
    protected static function input(array $fields): array
    {
        return Payload::objects($fields['settings'] ?? null);
    }

    /**
     * The route's body is the row list itself, not `{settings: [...]}`.
     */
    public static function routeBodySchema(): array
    {
        return ['type' => 'array', 'description' => 'The directives to set: the list of rows is the whole body, not a field of an object.', 'items' => self::ROW];
    }
}
