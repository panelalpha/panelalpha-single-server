<?php

namespace PanelAlpha\EngineClient\Api;

use PanelAlpha\EngineClient\EngineClient;
use PanelAlpha\EngineClient\EngineProject;
use PanelAlpha\EngineClient\Support\Payload;

/**
 * A WordPress project's edge cache. No PanelAlpha Engine has one: only a
 * WP Cloud server of the Multi edition answers these paths.
 */
final class EdgeCacheApi
{
    public function __construct(readonly EngineClient $engine) {}

    /**
     * Whether the cache is on and whether defensive mode is on. A missing
     * flag is off.
     *
     * @return array{enabled: bool, defensive_mode: bool}
     */
    public function state(EngineProject $project): array
    {
        $data = Payload::object($this->engine->get($project->enginePath('edge-cache'))->json('data'));

        return [
            'enabled' => Payload::bool($data['enabled'] ?? null) === true,
            'defensive_mode' => Payload::bool($data['defensive_mode'] ?? null) === true,
        ];
    }

    /** Turn the cache on or off. */
    public function setEnabled(EngineProject $project, bool $enabled): void
    {
        $this->engine->put($project->enginePath('edge-cache'), ['enabled' => $enabled]);
    }

    /** Empty the cache of the whole site. */
    public function purge(EngineProject $project): void
    {
        $this->engine->post($project->enginePath('edge-cache/purge'));
    }

    /**
     * Turn defensive mode on until `$until` (Unix time), or off with 0.
     */
    public function setDefensiveMode(EngineProject $project, int $until): void
    {
        $this->engine->put($project->enginePath('edge-cache/defensive-mode'), ['until' => $until]);
    }
}
