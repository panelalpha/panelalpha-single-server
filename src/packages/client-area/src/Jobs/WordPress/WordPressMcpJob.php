<?php

namespace PanelAlpha\ClientArea\Jobs\WordPress;

use PanelAlpha\ClientArea\Contracts\ChangesOutsideThePanel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Contracts\DiagnosticMode;
use PanelAlpha\ClientArea\Events\ClientAreaNotificationRequested;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\WordPressMcp;
use PanelAlpha\ClientArea\Support\EngineErrors;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;
use PanelAlpha\EngineClient\Exceptions\ProjectProtectedException;
use PanelAlpha\ClientArea\Support\ProtectedProject;
use Throwable;

/**
 * Enables or disables a project's WordPress MCP connector: one try, skipped in
 * diagnostic mode, and a `user.instance.wordpress_mcp.*` notification when it
 * ends, which the Client Area's WordPress MCP page waits for.
 */
final class WordPressMcpJob implements ShouldQueue, ChangesOutsideThePanel
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const string ENABLE = 'enable';

    public const string DISABLE = 'disable';

    /** A framework failure (timeout, MaxAttemptsExceeded) never forwards its raw text. */
    public const string GENERIC_FAILURE = 'The WordPress MCP connector could not be changed.';

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(
        public readonly int $applicationId,
        public readonly string $action,
    ) {
        $this->onQueue(RunWordPressActionJob::QUEUE);
        $this->onConnection(RunWordPressActionJob::CONNECTION);
    }

    public function handle(WordPressMcp $mcp, DiagnosticMode $diagnosticMode): void
    {
        $application = Application::query()->find($this->applicationId);
        if ($application === null || $diagnosticMode->blockedEntity($application) !== null) {
            return;
        }

        try {
            $this->action === self::ENABLE ? $mcp->install($application) : $mcp->remove($application);
        } catch (EngineException|EngineValidationException|ProjectProtectedException|ValidationException $e) {
            report($e);
            $this->notify($application, failed: true, message: self::message($e));

            return;
        }

        $this->notify($application, failed: false);
    }

    public function failed(?Throwable $exception = null): void
    {
        $application = Application::query()->find($this->applicationId);
        if ($application !== null) {
            $this->notify($application, failed: true, message: self::GENERIC_FAILURE);
        }
    }

    private function notify(Application $application, bool $failed, ?string $message = null): void
    {
        ClientAreaNotificationRequested::dispatch(
            $application,
            'user.instance.wordpress_mcp.'.$this->action.($failed ? '_failed' : '_finished'),
            message: $message,
            isError: $failed,
        );
    }

    private static function message(EngineException|EngineValidationException|ProjectProtectedException|ValidationException $e): string
    {
        if ($e instanceof EngineException) {
            return EngineErrors::message($e);
        }
        if ($e instanceof EngineValidationException) {
            $e = EngineErrors::validation($e);
        } elseif ($e instanceof ProjectProtectedException) {
            $e = ProtectedProject::refusal();
        }

        foreach (Payload::objects($e->errors()) as $messages) {
            foreach (Payload::strings($messages) as $message) {
                return $message;
            }
        }

        return self::GENERIC_FAILURE;
    }
}
