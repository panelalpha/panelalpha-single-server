<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\NativeAnswer;
use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCall;
use PanelAlpha\ClientArea\UserApi\UserApiRefusal;

/**
 * `wp_option_get`: read a WordPress option, the Engine's
 * `GET /projects/{username}/wp/options/{option}`.
 *
 * An option the site has never stored (`WPLANG` until the language is
 * changed) is `value: null`, not WP-CLI's 422 "Could not get 'X' option.
 * Does it exist?", since the Project Details page reads it on every load.
 * Any other failure stands.
 */
final class WpOptionGetTool extends EngineTool
{
    public const string NAME = 'wp_option_get';

    public const string TOOLSET = 'wpcli';

    public const string METHOD = 'GET';

    public const string ACCESS = 'secret';

    public const string ENGINE_PATH = '/projects/{username}/wp/options/{option}';

    public const array PATH = [
        'option' => 'option',
    ];

    public const array QUERY = WordPressInstall::ARGUMENTS;

    protected function call(McpToolCall $call): NativeAnswer
    {
        try {
            return parent::call($call);
        } catch (UserApiRefusal $e) {
            $option = Payload::string($call->arguments['option'] ?? null);
            if ($e->status !== 422 || $option === '' || ! str_contains($e->getMessage(), "Could not get '{$option}' option")) {
                throw $e;
            }
            [$engineId, $username] = $this->target($call);

            return new NativeAnswer(['data' => ['value' => null]], 200, $engineId, $username);
        }
    }

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read a WordPress option',
            'description' => 'Reads one option via `wp option get`. Optional `path` selects the install.',
            'inputSchema' => self::input([
                'option' => [
                    'description' => 'Option name.',
                    'type' => 'string',
                ],
                ...WordPressInstall::properties(),
            ], [
                'option',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
