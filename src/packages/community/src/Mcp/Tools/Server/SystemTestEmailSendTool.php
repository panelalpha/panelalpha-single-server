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
            'description' => 'exit_code 0 only means Exim accepted the message. status says what happened to it: delivered, delivered_unencrypted (delivered in plain text after STARTTLS to the relay failed, the TLS failure in reason), discarded (dropped on purpose: nobody received it), deferred (still queued; Exim retries it), failed (bounced, or the relay refused the login), not_sent (Exim did not take it) or unknown; reason is the Exim log line for a discard, a deferral or a bounce. An older Engine answers only some of these. A `config` sent here is used for this send only and nothing is saved, except on Engine 2.5.0, which merges it into the stored mail config: omit `config` to test the settings already stored.',
            'inputSchema' => self::input([
                'email' => [
                    'type' => 'string',
                ],
                'config' => [
                    'description' => 'Merged over the stored mail config for this send; a field left out keeps its stored value, and so does a password or API token sent as null. Engine 2.5.0 also stores it.',
                    'type' => 'object',
                ],
            ], [
                'email',
            ]),
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
