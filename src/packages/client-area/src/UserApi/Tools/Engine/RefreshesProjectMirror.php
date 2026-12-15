<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\Sync\ApplicationSynchronizer;
use PanelAlpha\ClientArea\UserApi\NativeAnswer;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCall;
use PanelAlpha\EngineClient\Api\ProjectsApi;
use PanelAlpha\EngineClient\Contracts\EngineResolver;
use Throwable;

/**
 * For a tool whose write changes a value the project read shows (the mirror of
 * the Engine project): after a 2xx answer the project is read from the Engine
 * and mirrored again. The write has already happened, so a failed refresh is
 * reported and the tool's answer is returned as it is: any failure, not only an
 * Engine one (a 422 on the read, a bad payload, the mirror's own write).
 */
trait RefreshesProjectMirror
{
    public function __construct(EngineResolver $engines, private readonly ApplicationSynchronizer $synchronizer)
    {
        parent::__construct($engines);
    }

    protected function call(McpToolCall $call): NativeAnswer
    {
        $answer = parent::call($call);

        if ($answer->status >= 200 && $answer->status < 300 && $call->project !== null) {
            try {
                $engine = $this->engines()->forEngine($call->project->engine_id);
                $this->synchronizer->mirror($call->project->engine_id, (new ProjectsApi($engine))->show($call->project->engineProject()));
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $answer;
    }
}
