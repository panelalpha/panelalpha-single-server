<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `system_exim_config_set`: the Engine's
 * `PUT /system/exim-config`, on the panel's own server.
 */
final class SystemEximConfigSetTool extends AccountEngineTool
{
    public const string NAME = 'system_exim_config_set';

    public const string TOOLSET = 'server';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/system/exim-config';

    public const array BODY = [
        'smarthost_provider' => 'smarthost_provider',
        'sendgrid_api_token' => 'sendgrid_api_token',
        'mailchannels_username' => 'mailchannels_username',
        'mailchannels_password' => 'mailchannels_password',
        'amazon_ses_smtp_endpoint' => 'amazon_ses_smtp_endpoint',
        'amazon_ses_starttls_port' => 'amazon_ses_starttls_port',
        'amazon_ses_smtp_username' => 'amazon_ses_smtp_username',
        'amazon_ses_smtp_password' => 'amazon_ses_smtp_password',
        'smtp_host' => 'smtp_host',
        'smtp_port' => 'smtp_port',
        'smtp_username' => 'smtp_username',
        'smtp_password' => 'smtp_password',
        'smtp_implicit_tls' => 'smtp_implicit_tls',
        'sender_domain' => 'sender_domain',
        'clear_secrets' => 'clear_secrets',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Update Exim mail server configuration',
            'description' => 'Update Exim mail server configuration.',
            'inputSchema' => self::input([
                'smarthost_provider' => [
                    'type' => 'string',
                ],
                'sendgrid_api_token' => [
                    'type' => 'string',
                ],
                'mailchannels_username' => [
                    'description' => 'The username itself; a `vault:` reference is refused, since a username is not a secret.',
                    'type' => 'string',
                ],
                'mailchannels_password' => [
                    'type' => 'string',
                ],
                'amazon_ses_smtp_endpoint' => [
                    'type' => 'string',
                ],
                'amazon_ses_starttls_port' => [
                    'type' => 'string',
                ],
                'amazon_ses_smtp_username' => [
                    'description' => 'The username itself; a `vault:` reference is refused, since a username is not a secret.',
                    'type' => 'string',
                ],
                'amazon_ses_smtp_password' => [
                    'type' => 'string',
                ],
                'smtp_host' => [
                    'type' => 'string',
                ],
                'smtp_port' => [
                    'type' => 'string',
                ],
                'smtp_username' => [
                    'description' => 'The username itself; a `vault:` reference is refused, since a username is not a secret.',
                    'type' => 'string',
                ],
                'smtp_password' => [
                    'type' => 'string',
                ],
                'smtp_implicit_tls' => [
                    'type' => 'boolean',
                ],
                'sender_domain' => [
                    'type' => 'string',
                ],
                'clear_secrets' => [
                    'description' => 'Stored passwords or API tokens to clear.',
                    'type' => 'array',
                ],
                'sendgrid_api_token_set' => [
                    'description' => 'Read back by system_exim_config_get; ignored, so that answer can be sent back as it is.',
                    'type' => 'boolean',
                ],
                'mailchannels_password_set' => [
                    'description' => 'Read back by system_exim_config_get; ignored, so that answer can be sent back as it is.',
                    'type' => 'boolean',
                ],
                'amazon_ses_smtp_password_set' => [
                    'description' => 'Read back by system_exim_config_get; ignored, so that answer can be sent back as it is.',
                    'type' => 'boolean',
                ],
                'smtp_password_set' => [
                    'description' => 'Read back by system_exim_config_get; ignored, so that answer can be sent back as it is.',
                    'type' => 'boolean',
                ],
            ], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
