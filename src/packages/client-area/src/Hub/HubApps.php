<?php

namespace PanelAlpha\ClientArea\Hub;

use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\EngineClient\Api\ContainersApi;
use PanelAlpha\EngineClient\Support\Payload;
use Throwable;

/**
 * The report's app list for PanelAlpha Hub (hub-connect-contract.md §6,
 * `apps`), the same in every product that reports: each app under its Client
 * Area id with its name, type, status, address and the Engine facts the
 * mirror holds (`HubAppFacts`). The product picks the applications.
 */
final class HubApps
{
    /** The Hub's cap on `apps`. */
    public const int MAX_APPS = 500;

    /** The Hub's limits on `apps.*.name` and `apps.*.public_url` (contract §6). */
    private const int MAX_NAME = 255;

    private const int MAX_URL = 255;

    /** The type the Engine gives an app it cannot tell (`app.type`). */
    private const string UNKNOWN_TYPE = 'other';

    /** How old the mirror's Engine answer may be to stand for now: the sync runs every minute. */
    private const int FRESH_SECONDS = 300;

    /** Engine calls for containers per report, so a large panel cannot make the report slow. */
    private const int MAX_CONTAINER_READS = 50;

    /**
     * The applications as the Hub lists them, from the local mirror: the
     * Engine's `projects/all` answer it keeps (`engine_payload`, synced every
     * minute) gives each its facts while that sync is recent. Only a running
     * container project costs an Engine call, for its containers.
     *
     * @param  iterable<Application>  $applications  at most MAX_APPS, in the order the Hub lists them
     * @return list<array{id?: string, name: string, type: string, status: string, public_url?: string, domain?: string|null, created_at?: string|null, framework?: string|null, healthy?: bool|null, allocation?: array<string, int|float|null>, usage?: array<string, int|float|null>|null, disk?: array<string, int|string|null>|null, containers?: list<array<string, int|float|string|null>>}>
     */
    public static function report(iterable $applications): array
    {
        $apps = [];
        $containerReads = 0;
        foreach ($applications as $app) {
            if (count($apps) >= self::MAX_APPS) {
                break;
            }
            $name = self::name($app);
            if ($name === '') {
                continue;
            }
            $row = [
                'name' => mb_substr($name, 0, self::MAX_NAME),
                // The Hub requires a type, and its `required` refuses an empty
                // one: a project whose type is not read yet is the Engine's
                // `other` until it is.
                'type' => (string) $app->type !== '' ? (string) $app->type : self::UNKNOWN_TYPE,
                'status' => (string) $app->status,
            ];
            // Stable and never reused (SQLite's AUTOINCREMENT): the id in every Client Area URL.
            if ($app->exists) {
                $row = ['id' => (string) $app->id] + $row;
            }
            // The site's address, so the Hub can link the app like an Engine's;
            // one longer than the Hub takes is left out, not cut.
            $url = $app->url();
            if ($url !== '' && strlen($url) <= self::MAX_URL) {
                $row['public_url'] = $url;
            }

            $project = self::freshPayload($app);
            $containers = null;
            if ($project !== null && $app->isContainer() && Payload::object($project['usage'] ?? null) !== [] && $containerReads < self::MAX_CONTAINER_READS) {
                $containerReads++;
                $containers = self::containers($app);
            }
            $apps[] = $row + HubAppFacts::of($app, $project, $containers);
        }

        return $apps;
    }

    /**
     * The name the Client Area shows (ProjectPresenter): `name` is null on most
     * projects, and the Hub refuses the whole report (422) for an empty
     * `apps.*.name`, which leaves the pairing never confirmed. Empty only for a
     * project without a name, an Engine username and a domain.
     */
    public static function name(Application $app): string
    {
        $name = (string) ($app->name ?? '');
        if ($name === '') {
            $name = $app->engine_username !== '' ? $app->engine_username : (string) ($app->domain ?? '');
        }

        return $name;
    }

    /**
     * The mirror's last Engine answer for an app while the sync is recent; null
     * once the Engine has not been read for a while (down, or never synced).
     *
     * @return array<string, mixed>|null
     */
    public static function freshPayload(Application $app): ?array
    {
        $synced = $app->synced_at;
        if (! is_array($app->engine_payload) || $synced === null || $synced->lt(now()->subSeconds(self::FRESH_SECONDS))) {
            return null;
        }

        return $app->engine_payload;
    }

    /**
     * The latest sample of each of an app's containers; null when the Engine
     * does not answer, so the app keeps the rest of its facts.
     *
     * @return list<array<string, mixed>>|null
     */
    private static function containers(Application $app): ?array
    {
        try {
            return (new ContainersApi($app->engine()))->metrics($app->engineProject());
        } catch (Throwable) {
            return null;
        }
    }
}
