<?php

namespace PanelAlpha\ClientArea\UserApi;

use PanelAlpha\ClientArea\Models\Application;

/**
 * The panel's own answer to a user API call (a tool's, {@see Tools\McpTool}): the JSON
 * `data`, the status, and for the activity log the server (0: across
 * servers) and the project it concerned.
 */
final readonly class NativeAnswer
{
    /**
     * @param  array<array-key, mixed>  $data
     */
    public function __construct(
        public array $data,
        public int $status = 200,
        public int $engineId = 0,
        public ?string $project = null,
    ) {}

    /**
     * An answer about one project, logged under its server and username.
     *
     * @param  array<array-key, mixed>  $data
     */
    public static function ofProject(array $data, Application $project, int $status = 200): self
    {
        return new self($data, $status, $project->engine_id, (string) $project->engine_username);
    }
}
