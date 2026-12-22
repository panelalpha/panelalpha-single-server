<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\Contracts\WordPressSsoRestriction;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\WordPressService;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\NativeAnswer;
use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCall;
use PanelAlpha\ClientArea\UserApi\UserApiRefusal;
use PanelAlpha\EngineClient\Contracts\EngineResolver;

/**
 * `wp_user_password_set`: the Engine's
 * `PUT /projects/{username}/wp/users/{user}/password`. A panel user limited to
 * one WordPress user ({@see WordPressSsoRestriction}) sets only that one's
 * password, and only on the project's own install: in another install the same
 * id is another user.
 */
final class WpUserPasswordSetTool extends EngineTool
{
    public const string NAME = 'wp_user_password_set';

    public const string TOOLSET = 'wp-users';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/projects/{username}/wp/users/{user}/password';

    public const array BODY = [
        'password' => 'password',
        ...WordPressInstall::ARGUMENTS,
    ];

    public function __construct(
        EngineResolver $engines,
        private readonly WordPressSsoRestriction $restriction,
        private readonly WordPressService $wordpress,
    ) {
        parent::__construct($engines);
    }

    protected function call(McpToolCall $call): NativeAnswer
    {
        $only = $this->restriction->wordPressUserIdFor($call->user, self::project($call));

        return parent::call($only === null ? $call : $this->onAssignedUser($call, $only));
    }

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Set a WordPress user password',
            'description' => 'Sets the password to a value the caller provides. There is no named operation that generates a password and prints it. Optional `path` selects the install.',
            'inputSchema' => self::input([
                'user' => [
                    'description' => 'WordPress user login or ID.',
                    'type' => 'string',
                ],
                'password' => [
                    'minLength' => 8,
                    'type' => 'string',
                ],
                ...WordPressInstall::properties(),
            ], [
                'user',
                'password',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }

    /**
     * The call with the assigned user's id, which WP-CLI cannot read as
     * another user's login or e-mail address.
     *
     * @throws UserApiRefusal
     */
    private function onAssignedUser(McpToolCall $call, int $only): McpToolCall
    {
        if (self::namesAnInstall($call) || ! $this->isUser(self::project($call), $only, Payload::string($call->arguments['user'] ?? null))) {
            throw UserApiRefusal::forbidden(Payload::string(__('client-area::general.wordpress_user_restricted')));
        }

        return $call->withArguments(['user' => (string) $only] + $call->arguments);
    }

    private static function namesAnInstall(McpToolCall $call): bool
    {
        return Payload::nullableString($call->arguments['path'] ?? null) !== null
            || Payload::nullableString($call->arguments['service'] ?? null) !== null;
    }

    /** WP-CLI reads a number as an id, even when it is another user's login. */
    private function isUser(Application $project, int $userId, string $named): bool
    {
        if (is_numeric($named)) {
            return $named === (string) $userId;
        }
        $user = $this->wordpress->users($project, null, $userId)[0] ?? [];

        return in_array($named, [$user['username'] ?? null, $user['email'] ?? null], true);
    }
}
