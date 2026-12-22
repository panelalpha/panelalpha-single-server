<?php

namespace PanelAlpha\ClientArea\Projects;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Contracts\ServiceDirectory;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Api\WordPressApi;

/**
 * The WordPress MCP connector of a project: the official WordPress MCP Adapter
 * plugin, which registers the MCP server `mcp-adapter-default-server` at
 * `/wp-json/mcp/mcp-adapter-default-server`.
 *
 * Driven through the Engine's `wp/*` endpoints; the Engine installs the same
 * release the 1.x panel shipped (v0.5.0) from its URL.
 */
final class WordPressMcp
{
    /** Old `McpInterface::MCP_CONNECTOR_SLUG`. */
    public const string PLUGIN = 'mcp-adapter';

    /** Old `McpInterface::MCP_SERVER_ID`. */
    public const string SERVER_ID = 'mcp-adapter-default-server';

    /** The release the old panel shipped (its connector README: "Bundled release: v0.5.0"). */
    public const string PACKAGE_URL = 'https://github.com/WordPress/mcp-adapter/releases/download/v0.5.0/mcp-adapter.zip';

    /** Old `AbstractMcp::checkWordPressVersion()`: the Abilities API ships in WordPress 6.8. */
    public const string MINIMUM_WORDPRESS = '6.8';

    /** Old `api/messages.mcp_requires_wp`. */
    public const string WORDPRESS_TOO_OLD = 'WordPress 6.8 or newer is required to enable the MCP connector.';

    /** WP-CLI downloads and unpacks the release; the default 30 s Engine timeout would fail it. */
    public const int ENGINE_TIMEOUT_SECONDS = 600;

    public function __construct(private readonly ServiceDirectory $services) {}

    /**
     * `GET /projects/{id}/wordpress/mcp` (old `McpController::show()`): the
     * connector's state – `disabled` without an active plugin, `active` when
     * the endpoint answers, `endpoint_unavailable` when the plugin is active
     * but the endpoint is not there – its endpoint, the client config and the
     * endpoint's health.
     *
     * @return array{state: string, endpoint: string, config_json: string, health_check: array{status: string, http_code: int|null}}
     */
    public function status(Application $application): array
    {
        $active = $this->pluginActive($application);
        [$url, $health] = $this->reachableEndpoint($application);
        $state = 'disabled';
        if ($active) {
            $state = $health['status'] === 'ok' ? 'active' : 'endpoint_unavailable';
        }

        return [
            'state' => $state,
            'endpoint' => $url,
            'config_json' => $this->configJson($application, $url),
            'health_check' => $health,
        ];
    }

    /**
     * The pretty endpoint, or the `?rest_route=` one when only that answers.
     * A site on plain permalinks (a fresh install has no permalink structure)
     * has no `/wp-json/` rewrite, so the pretty URL is a 404 there while
     * WordPress serves the same route through the query parameter.
     *
     * @return array{0: string, 1: array{status: string, http_code: int|null}}
     */
    private function reachableEndpoint(Application $application): array
    {
        $url = $this->url($application);
        $health = $this->endpointHealth($application, $url);
        if ($health['status'] !== 'endpoint_not_found') {
            return [$url, $health];
        }

        $plain = $this->plainPermalinkUrl($application);
        $plainHealth = $this->endpointHealth($application, $plain);

        return $plainHealth['status'] === 'ok' ? [$plain, $plainHealth] : [$url, $health];
    }

    /**
     * Old `AbstractMcp::install()`: WordPress 6.8 or newer, then the plugin
     * installed over any copy there and activated. A new copy gets
     * auto-updates when the site's plugins have them on ({@see NewItemAutoUpdates}).
     */
    public function install(Application $application): void
    {
        $api = $this->api($application);
        $version = Payload::string($api->core($application->engineProject())['version'] ?? null);
        if ($version === '' || version_compare($version, self::MINIMUM_WORDPRESS, '<')) {
            throw ValidationException::withMessages(['wordpress' => [self::WORDPRESS_TOO_OLD]]);
        }

        $project = $application->engineProject();
        NewItemAutoUpdates::install($api, $project, NewItemAutoUpdates::PLUGIN, self::PLUGIN, static fn () => $api->installPlugin($project, ['url' => self::PACKAGE_URL, 'force' => true]));
        $api->activatePlugin($application->engineProject(), self::PLUGIN);
    }

    /**
     * Old `AbstractMcp::remove()`: nothing to do without the plugin; otherwise
     * deactivated and deleted.
     */
    public function remove(Application $application): void
    {
        $api = $this->api($application);
        if (! $this->pluginInstalled($api, $application)) {
            return;
        }

        $api->deactivatePlugin($application->engineProject(), self::PLUGIN);
        $api->deletePlugin($application->engineProject(), self::PLUGIN);
    }

    /**
     * Old `AbstractMcp::getUrl()`: the site URL plus the adapter's route.
     */
    public function url(Application $application): string
    {
        return rtrim($application->siteUrl(), '/').'/wp-json/mcp/'.self::SERVER_ID;
    }

    /**
     * The same route on a site with plain permalinks.
     */
    public function plainPermalinkUrl(Application $application): string
    {
        return rtrim($application->siteUrl(), '/').'/?rest_route=/mcp/'.self::SERVER_ID;
    }

    /**
     * Old `AbstractMcp::configJson()`: the plan's template with `{{endpoint}}`
     * and `{{wp_api_url}}` filled in, else the `@automattic/mcp-wordpress-remote`
     * config with placeholder credentials.
     */
    public function configJson(Application $application, ?string $url = null): string
    {
        $url ??= $this->url($application);
        $template = $this->services->ofApplication($application)->wordpressMcpConfigTemplate;
        if ($template !== '') {
            return str_replace(['{{endpoint}}', '{{wp_api_url}}'], [$url, $url], $template);
        }

        return json_encode([
            'mcpServers' => [
                'wordpress' => [
                    'command' => 'npx',
                    'args' => ['-y', '@automattic/mcp-wordpress-remote@latest'],
                    'env' => [
                        'WP_API_URL' => $url,
                        'WP_API_USERNAME' => 'your-wp-username',
                        'WP_API_PASSWORD' => 'your-application-password',
                    ],
                ],
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * Old `AbstractMcp::checkEndpointHealth()`: a JSON-RPC `initialize` POST
     * to the endpoint – a 404 is `endpoint_not_found`, any other answer `ok`,
     * no answer `unreachable`. Redirects are not followed.
     *
     * @return array{status: string, http_code: int|null}
     */
    public function endpointHealth(Application $application, ?string $url = null): array
    {
        $url ??= $this->url($application);
        if (! str_starts_with($url, 'https://')) {
            return ['status' => 'unreachable', 'http_code' => null];
        }

        try {
            $code = Http::withOptions(['allow_redirects' => false])
                ->timeout(10)
                ->post($url, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize'])
                ->status();
        } catch (ConnectionException) {
            return ['status' => 'unreachable', 'http_code' => null];
        }

        return $code === 404
            ? ['status' => 'endpoint_not_found', 'http_code' => 404]
            : ['status' => 'ok', 'http_code' => $code];
    }

    /**
     * Old `AbstractMcp::getStatus()`: installed and `active`.
     */
    private function pluginActive(Application $application): bool
    {
        $api = $this->api($application);
        if (! $this->pluginInstalled($api, $application)) {
            return false;
        }

        return ($api->plugin($application->engineProject(), self::PLUGIN)['status'] ?? null) === 'active';
    }

    private function pluginInstalled(WordPressApi $api, Application $application): bool
    {
        return ($api->pluginInstalled($application->engineProject(), self::PLUGIN)['installed'] ?? null) === true;
    }

    private function api(Application $application): WordPressApi
    {
        return new WordPressApi($application->engine()->withTimeout(self::ENGINE_TIMEOUT_SECONDS), $application->wordpressInstallPath());
    }
}
