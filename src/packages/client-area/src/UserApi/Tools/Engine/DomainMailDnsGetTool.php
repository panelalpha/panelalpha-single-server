<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `domain_mail_dns_get`: list and check the mail DNS records of a domain, the Engine's
 * `GET /projects/{username}/domains/{domain}/mail-dns`.
 */
final class DomainMailDnsGetTool extends EngineTool
{
    public const string NAME = 'domain_mail_dns_get';

    public const string TOOLSET = 'domains';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/projects/{username}/domains/{domain}/mail-dns';

    public const array PATH = [
        'domain' => 'domain',
    ];

    public const array QUERY = [
        'check' => 'check',
        'dkim_selector' => 'dkim_selector',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List and check the mail DNS records of a domain',
            'description' => 'The SPF, DKIM, DMARC and MX records mail sent from this domain through this host needs. With a relay sender domain set, mail is sent as that domain, and the records are its. With check=1 each record is looked up and gets a status: ok, missing, wrong or unknown. The engine does not sign mail; DKIM comes from a relay, whose selector dkim_selector checks.',
            'inputSchema' => self::input([
                'domain' => [
                    'type' => 'string',
                ],
                'check' => [
                    'description' => 'Look the records up in DNS.',
                    'type' => 'boolean',
                ],
                'dkim_selector' => [
                    'description' => 'The DKIM selector the relay signs with, to check its key.',
                    'type' => 'string',
                ],
            ], [
                'domain',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
