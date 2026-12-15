<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\Access\Privileges;
use PanelAlpha\ClientArea\Contracts\AccessResolver;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\NativeAnswer;
use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCall;
use PanelAlpha\ClientArea\UserApi\UserApiRefusal;
use PanelAlpha\EngineClient\Contracts\EngineResolver;

/**
 * `wp_option_set`: update a WordPress option, the Engine's
 * `PUT /projects/{username}/wp/options/{option}`.
 *
 * `blog_public` is the Security page's search engine indexing switch, so
 * writing it needs what the page's own route needs
 * ({@see Privileges::SEARCH_ENGINE_INDEXING}) besides this tool's area: a plan
 * that switches the page off is not worked around. WordPress stores option
 * names in a case-insensitive column, so the name is compared that way.
 */
final class WpOptionSetTool extends EngineTool
{
    public const string NAME = 'wp_option_set';

    public const string TOOLSET = 'wpcli';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/projects/{username}/wp/options/{option}';

    public const array PATH = [
        'option' => 'option',
    ];

    public const array BODY = [
        'value' => 'value',
        ...WordPressInstall::ARGUMENTS,
    ];

    public function __construct(EngineResolver $engines, private readonly AccessResolver $access)
    {
        parent::__construct($engines);
    }

    protected function call(McpToolCall $call): NativeAnswer
    {
        if (strtolower(trim(Payload::string($call->arguments['option'] ?? null))) === 'blog_public' && $call->project !== null) {
            foreach (Privileges::SEARCH_ENGINE_INDEXING as $privilege) {
                if (! $this->access->allows($call->user, $call->project, $privilege)) {
                    throw new UserApiRefusal(403, 'Your access to this project does not allow changing search engine indexing.');
                }
            }
        }

        return parent::call($call);
    }

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Update a WordPress option',
            'description' => 'Updates an option via `wp option update`, so siteurl, home, and blog_public are writable without their own routes. Optional `path` selects the install.',
            'inputSchema' => self::input([
                'option' => [
                    'description' => 'Option name.',
                    'type' => 'string',
                ],
                'value' => [
                    'description' => 'Stored as sent; an empty string clears the option. Example: https://example.test.',
                    'type' => 'string',
                ],
                ...WordPressInstall::properties(),
            ], [
                'option',
                'value',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
