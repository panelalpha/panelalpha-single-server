<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `account_update`: the user's own name, company and preferences.
 */
final class AccountUpdateTool extends RouteTool
{
    public const string NAME = 'account_update';

    public const string ROUTE = 'account.update';

    public const string TOOLSET = 'account';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const string SCOPE = self::ACCOUNT;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Change your profile',
            'description' => 'Change your name, company, language and the new-device sign-in alert.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'first_name' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Your first name.'],
                    'last_name' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Your last name.'],
                    'company_name' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Your company.'],
                    'language' => ['type' => 'string', 'description' => 'The Client Area\'s language, for example `en`.'],
                    'new_device_detection' => ['type' => 'string', 'description' => 'How a sign-in from a new device is reported.'],
                ],
                'required' => ['first_name', 'last_name'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
