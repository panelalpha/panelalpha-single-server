<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\Hosting\PreviewTunnelService;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\NativeAnswer;
use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCall;

/**
 * `tunnel_delete`: remove a public tunnel hostname, the Engine's
 * `DELETE /projects/{username}/domains/{domain}/tunnels/{hostname}`.
 */
final class TunnelDeleteTool extends EngineTool
{
    public const string NAME = 'tunnel_delete';

    public const string TOOLSET = 'tunnels';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/projects/{username}/domains/{domain}/tunnels/{hostname}';

    public const array PATH = [
        'domain' => 'domain',
        'hostname' => 'hostname',
    ];

    protected function call(McpToolCall $call): NativeAnswer
    {
        $answer = parent::call($call);
        if ($answer->status >= 200 && $answer->status < 300 && $call->project !== null) {
            PreviewTunnelService::forget($call->project, Payload::string($call->arguments['hostname'] ?? null));
        }

        return $answer;
    }

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Remove a public tunnel hostname',
            'description' => 'Cloudflare tunnels lose their DNS record and ingress rule. A PanelAlpha Online hostname is released here and at the proxy, so the label can be taken again. A remote delete that fails is logged rather than raised: the local row goes either way, and the registration then expires on its own. The hostname\'s registration is gone for good; this cannot be undone. Ask the operator to confirm first.',
            'inputSchema' => self::input([
                'domain' => [
                    'type' => 'string',
                ],
                'hostname' => [
                    'type' => 'string',
                ],
            ], [
                'domain',
                'hostname',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
