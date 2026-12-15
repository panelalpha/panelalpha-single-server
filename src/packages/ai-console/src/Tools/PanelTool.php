<?php

namespace PanelAlpha\AiConsole\Tools;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Approvals\Approval;
use Laravel\Ai\Concerns\InteractsWithApprovals;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use PanelAlpha\AiConsole\Files\ConsoleFiles;
use PanelAlpha\AiConsole\Support\ConsoleApprovals;
use PanelAlpha\AiConsole\Support\ToolGrants;
use PanelAlpha\AiConsole\Vision\Vision;
use PanelAlpha\ClientArea\Contracts\PanelUser;
use PanelAlpha\ClientArea\Contracts\UserActionGate;
use PanelAlpha\ClientArea\Support\DemoMode;
use PanelAlpha\ClientArea\Support\DemoModeRefusal;
use PanelAlpha\ClientArea\Support\EngineErrors;
use PanelAlpha\ClientArea\Support\ProtectedProject;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;
use PanelAlpha\EngineClient\Exceptions\EngineWriteRefusedException;
use PanelAlpha\EngineClient\Exceptions\ProjectProtectedException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * A tool of the console itself, beside the panel's MCP tools: it runs the
 * Client Area's own services and checks as the conversation's user, never a
 * user named in the model's arguments.
 *
 * A refusal (a validation error, a plan or privilege check, an Engine 422,
 * a password change or forced 2FA the user must see to first) answers
 * `{"error": …}` to the model, which can read it and tell the user; the turn
 * goes on. Approvals follow the console's mode
 * ({@see ConsoleApprovals}): these tools are not destructive. An image a tool
 * keeps for the user ({@see self::show()}) follows the JSON as an
 * `[image:<name>]` marker, as an MCP tool's images do (and the model sees
 * it in its next step when {@see Vision} allows).
 */
abstract class PanelTool implements Approvable, Tool
{
    use InteractsWithApprovals;

    /** The prefix of the console tools' names, beside the MCP tools' `mcp_tools_`. */
    public const string PREFIX = 'panel_';

    public const string NOT_FOUND = 'Not found: it does not exist or it is not one of yours.';

    /** @var list<string> the console files the current call shows the user ({@see self::show()}) */
    private array $shown = [];

    /**
     * @param  ToolGrants|null  $grants  the tools the user allowed for the conversation and their auto-approve
     */
    public function __construct(protected readonly PanelUser $user, protected readonly ?ToolGrants $grants = null) {}

    abstract public function name(): string;

    /**
     * The tool's work; its answer is sent to the model as JSON.
     *
     * @return array<string, mixed>
     *
     * @throws ValidationException a refused argument or check
     * @throws EngineValidationException an Engine 422
     * @throws ProjectProtectedException a project the Engine protects
     * @throws ModelNotFoundException a project that is not the user's
     * @throws HttpExceptionInterface a Client Area abort (403, 404)
     * @throws EngineException the Engine is down or failed
     * @throws EngineWriteRefusedException a change a demo panel does not send
     */
    abstract protected function run(Request $request): array;

    final public function handle(Request $request): string
    {
        $this->takeShown();
        // The Client Area routes' `user-action` check, which these tools do not pass through.
        $pending = app(UserActionGate::class)->refusal($this->user);
        if ($pending !== null) {
            return self::json(['error' => $pending]);
        }
        try {
            $answer = $this->run($request);
        } catch (ValidationException $e) {
            $answer = self::refusal($e);
        } catch (EngineValidationException $e) {
            $answer = self::refusal(EngineErrors::validation($e));
        } catch (ProjectProtectedException) {
            $answer = self::refusal(ProtectedProject::refusal());
        } catch (ModelNotFoundException) {
            $answer = ['error' => self::NOT_FOUND];
        } catch (DemoModeRefusal|EngineWriteRefusedException) {
            $answer = ['error' => DemoMode::message()];
        } catch (HttpExceptionInterface $e) {
            $answer = ['error' => match ($e->getStatusCode()) {
                403 => PanelProjects::NO_PRIVILEGE,
                404 => self::NOT_FOUND,
                default => $e->getMessage() !== '' ? $e->getMessage() : 'The panel refused the request.',
            }];
        } catch (EngineException $e) {
            if ($e instanceof EngineRequestException) {
                report($e);
            }
            $answer = ['error' => EngineErrors::message($e)];
        }

        $shown = $this->takeShown();
        if ($shown === []) {
            return self::json($answer);
        }

        // The console renders a marker's image in the call's result (`ConversationPresenter`); the model reads the JSON.
        $markers = array_map(static fn (string $name): string => sprintf(ConsoleFiles::MARKER, $name), $shown);

        return self::json($answer)."\n\n".implode("\n", $markers)."\n".app(Vision::class)->imagesLine();
    }

    /** Show the user an image the call kept (`ConsoleFiles::storeToolImage()`) beside its answer. */
    protected function show(string $name): void
    {
        $this->shown[] = $name;
    }

    /**
     * The images the call showed, forgotten for the next call.
     *
     * @return list<string>
     */
    private function takeShown(): array
    {
        $shown = $this->shown;
        $this->shown = [];

        return $shown;
    }

    protected function needsApproval(Request $request): Approval|bool
    {
        $verdict = ConsoleApprovals::judge(
            $this->name(),
            false,
            [$this->name()],
            [$this->name()],
            $this->grants?->names() ?? [],
            $this->grants?->autoApprove() ?? false,
        );
        $this->grants?->record($request->toolCallId(), $verdict['ran']);

        return $verdict['approval'];
    }

    /**
     * @return array{error: string, errors: array<string, list<string>>}
     */
    private static function refusal(ValidationException $e): array
    {
        /** @var array<string, list<string>> $errors */
        $errors = $e->errors();

        return ['error' => $e->getMessage(), 'errors' => $errors];
    }

    /**
     * @param  array<string, mixed>  $answer
     */
    private static function json(array $answer): string
    {
        return (string) json_encode($answer, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
