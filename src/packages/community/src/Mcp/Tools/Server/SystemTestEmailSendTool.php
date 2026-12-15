<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `system_test_email_send`: the Engine's
 * `POST /system/exim-send-test-email`, on the panel's own server.
 */
final class SystemTestEmailSendTool extends AccountEngineTool
{
    public const string NAME = 'system_test_email_send';

    public const string TOOLSET = 'server';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/system/exim-send-test-email';

    public const array BODY = [
        'email' => 'email',
        'config' => 'config',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Send a test email via Exim',
            'description' => 'exit_code 0 only means Exim accepted the message. status says what happened to it: delivered, deferred (still queued; Exim retries it), failed (bounced), not_sent (Exim did not take it) or unknown; reason is the Exim log line for a deferral or a bounce. A `config` sent here is merged into the stored mail config and the Exim config rebuilt before the send, so it is not a throwaway: omit `config` to test the settings already stored, or expect the host\'s mail to run on what you send.',
            'inputSchema' => self::input([
                'email' => [
                    'type' => 'string',
                ],
                'config' => [
                    'description' => 'Merged into the stored mail config and applied (Exim rebuilt) before the send; a field left out keeps its stored value, and so does a password or API token sent as null.',
                    'type' => 'object',
                ],
            ], [
                'email',
            ]),
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
