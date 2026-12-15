<?php

namespace PanelAlpha\Community\Hub;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use PanelAlpha\ClientArea\Contracts\ApplicationRepository;
use PanelAlpha\ClientArea\Contracts\PanelUrl;
use PanelAlpha\ClientArea\Hub\HubApps;
use PanelAlpha\ClientArea\Hub\HubServer;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\Hub\Contracts\HubHost;
use PanelAlpha\Hub\Contracts\HubInstallation;
use PanelAlpha\Hub\Contracts\HubPanel;
use PanelAlpha\Hub\HubClient;
use Throwable;

/**
 * What the Community panel tells PanelAlpha Hub: product `single-server-community`, the
 * panel's install id (`app_id`), the panel's own address, the Engine host's
 * name and IPv4 address, no licence, the synced projects with their ids,
 * addresses and Engine facts, the server's usage, throughput and host facts,
 * and the Engine version. The app list and the server facts are the Client
 * Area's ({@see HubApps}, {@see HubServer}), which the paid single-server
 * panel reports too.
 */
final class CommunityHubPanel implements HubHost, HubInstallation, HubPanel
{
    public function __construct(
        private readonly HubServer $server,
        private readonly ApplicationRepository $applications,
        private readonly PanelUrl $panelUrl,
        private readonly PanelAppId $appId,
    ) {}

    public function product(): string
    {
        return self::COMMUNITY;
    }

    /**
     * The `app_id` setting, made when missing; null when the settings cannot
     * be read, so the connect request and the report still go out.
     */
    public function appId(): ?string
    {
        try {
            $id = $this->appId->get();
        } catch (Throwable) {
            return null;
        }

        return $id !== '' ? $id : null;
    }

    public function version(): string
    {
        return config()->string('community.panel_version');
    }

    public function adminUrl(): string
    {
        return HubClient::origin($this->panelUrl->base());
    }

    /** The server's own name ({@see HubServer::name()}), else the panel's address. */
    public function hostname(string $adminUrl): string
    {
        return $this->server->name() ?? (string) parse_url($adminUrl, PHP_URL_HOST);
    }

    public function ip(): string
    {
        return $this->server->defaultIpv4();
    }

    public function licenseKey(): ?string
    {
        return null;
    }

    /**
     * The synced applications under their Client Area id ({@see HubApps}).
     * Community has one owner, so any user sees every application.
     */
    public function apps(): array
    {
        return HubApps::report($this->mirrored());
    }

    /**
     * The applications the Hub lists, in Client Area order (at most 500).
     *
     * @return Collection<int, Application>
     */
    public function mirrored(): Collection
    {
        $model = config()->string('auth.providers.users.model');
        $user = is_a($model, Authenticatable::class, true) && is_a($model, Model::class, true)
            ? $model::query()->first()
            : null;
        if (! $user instanceof Authenticatable) {
            return new Collection;
        }

        return $this->applications->forUser($user, false)->take(HubApps::MAX_APPS)->values();
    }

    public function resourceUsage(): ?array
    {
        return $this->server->resourceUsage();
    }

    public function host(): ?array
    {
        return $this->server->host();
    }

    public function engineVersion(): ?string
    {
        return $this->server->engineVersion();
    }
}
