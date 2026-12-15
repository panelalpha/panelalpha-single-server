<?php

namespace PanelAlpha\EngineClient\Api;

use Illuminate\Http\Client\Response;
use PanelAlpha\EngineClient\EngineClient;
use PanelAlpha\EngineClient\EngineProject;
use PanelAlpha\EngineClient\Support\Payload;

/**
 * The Engine's per-project settings (`/projects/{u}/settings/{key}`): values
 * the Engine needs and the project cannot carry in its own files, such as the
 * Cloudflare API token a Cloudflare tunnel runs on. A secret is never read
 * back in full: the Engine answers it redacted.
 *
 * Engine: core/app/Http/Controllers/User/ProjectSettingController.php:50-180,
 * core/app/System/Project/Settings.php.
 */
final class ProjectSettingsApi
{
    /** The setting the Engine's Cloudflare tunnels run on. */
    public const string CLOUDFLARE_API_TOKEN = 'cloudflare-api-token';

    public function __construct(readonly EngineClient $engine) {}

    /**
     * One setting: `{key, value (redacted for a secret), set, secret}`.
     *
     * @return array<string, mixed>
     */
    public function get(EngineProject $project, string $key): array
    {
        return Payload::object($this->engine->get($project->enginePath('settings/'.rawurlencode($key)))->json('data'));
    }

    /**
     * Store one setting. A Cloudflare API token is checked with Cloudflare
     * first and the answer names its account (`account_id`, `account_name`);
     * a token Cloudflare refuses is a 422 on `value`.
     *
     * @return array<string, mixed>
     */
    public function set(EngineProject $project, string $key, string $value): array
    {
        return Payload::object($this->engine->put($project->enginePath('settings/'.rawurlencode($key)), [
            'value' => $value,
        ])->json('data'));
    }

    /**
     * Clear one setting. The Engine refuses to clear the Cloudflare token
     * while Cloudflare tunnels depend on it (422 on `key`) unless `force`,
     * which tears them down first.
     */
    public function clear(EngineProject $project, string $key, bool $force = false): Response
    {
        return $this->engine->delete($project->enginePath('settings/'.rawurlencode($key)), $force ? ['force' => true] : []);
    }
}
