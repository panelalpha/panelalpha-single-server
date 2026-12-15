<?php

namespace PanelAlpha\ClientArea\Access;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use PanelAlpha\ClientArea\Contracts\ApplicationRepository;
use PanelAlpha\EngineClient\EngineConnection;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Sync\ApplicationSynchronizer;

/**
 * Community: the single user sees every project on the single Engine.
 *
 * The user argument is intentionally unused – there is no ownership table in
 * Community. Reads refresh the local mirror when it is older than
 * config('client-area.sync_ttl').
 */
final class SingleOwnerApplicationRepository implements ApplicationRepository
{
    public function __construct(private readonly ApplicationSynchronizer $synchronizer) {}

    public function forUser(Authenticatable $user, bool $refresh = true): Collection
    {
        if ($refresh) {
            $this->synchronizer->syncIfStale(EngineConnection::DEFAULT_ID);
        }

        return Application::query()
            ->where('engine_id', EngineConnection::DEFAULT_ID)
            ->excludingSelf()
            ->orderBy('id')
            ->get();
    }

    public function findForUser(Authenticatable $user, int $id): Application
    {
        $query = fn () => Application::query()->where('engine_id', EngineConnection::DEFAULT_ID)->whereKey($id)->excludingSelf();

        // A project created on the Engine a moment ago may not be mirrored yet.
        if (! $query()->exists()) {
            $this->synchronizer->syncIfStale(EngineConnection::DEFAULT_ID);
        }

        return $query()->firstOrFail();
    }

    public function domainsInUse(): array
    {
        // Global integrity check over every mirrored domain, regardless of
        // owner, without an Engine call. A project's other names (addon
        // domains and aliases, the Engine's `domain_names`) count too, so a
        // new site cannot take over another site's alias.
        $domains = [];
        foreach (Application::query()
            ->where('engine_id', EngineConnection::DEFAULT_ID)
            ->orderBy('id')
            ->cursor() as $application) {
            foreach ($application->hostNames() as $domain) {
                $domains[] = $domain;
            }
        }

        return array_values(array_unique($domains));
    }
}
