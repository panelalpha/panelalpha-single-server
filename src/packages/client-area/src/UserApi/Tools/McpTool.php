<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\DemoMode;
use PanelAlpha\ClientArea\Support\EngineErrors;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\EngineMcpCalls;
use PanelAlpha\ClientArea\UserApi\NativeAnswer;
use PanelAlpha\ClientArea\UserApi\UserApiRefusal;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineUnavailableException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;
use PanelAlpha\EngineClient\Exceptions\EngineWriteRefusedException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * One MCP tool the panel defines and answers itself at `<panel>/mcp`
 * ({@see McpToolCatalogue}). What the gate reads is declared here, on the
 * class, so a new tool needs no change in the gate:
 *
 * - {@see NAME}: the tool's name, the one an Engine tool doing the same
 *   thing has, so a token's `permissions` keep naming it;
 * - {@see TOOLSET} and {@see ACCESS}: the {@see \PanelAlpha\ClientArea\UserApi\ApiPrivilegeMap}
 *   area and access (`read`, `write`, `secret`) a project tool is checked
 *   with; {@see DELETES} when it removes something;
 * - {@see SCOPE}: {@see PROJECT} for a tool on one project, named by its
 *   username as `name`, which the router resolves and checks before the call
 *   ({@see McpToolCall::$project}); {@see ACCOUNT} for one across the user's
 *   projects, which checks what it reaches itself;
 * - {@see LISTED}: an everyday tool `tools/list` names; every other is found
 *   with `search_tools` and run with `execute_tools` (or by name).
 *
 * {@see definition()} is the tool as `tools/list` describes it; {@see call()}
 * runs it, with its arguments held to the definition's input schema first
 * ({@see ToolArguments}). A refusal, a validation error or an Engine that
 * cannot be reached comes back from {@see answer()} as a {@see UserApiRefusal},
 * which the router answers as a tool error; so does an Engine change a demo
 * panel refused ({@see DemoMode}).
 */
abstract class McpTool
{
    public const string PROJECT = 'project';

    public const string ACCOUNT = 'account';

    /** @var string */
    public const string NAME = '';

    /** @var string */
    public const string TOOLSET = '';

    /** @var string */
    public const string METHOD = 'GET';

    /** @var string */
    public const string ACCESS = 'read';

    /**
     * The {@see \PanelAlpha\ClientArea\UserApi\ApiPrivilegeMap} area the tool
     * is checked with: its toolset's, unless the Client Area route it runs
     * guards it with another privilege than the toolset's other tools.
     */
    public static function area(): string
    {
        return \PanelAlpha\ClientArea\UserApi\ApiPrivilegeMap::areaOfToolset(Payload::string(static::TOOLSET));
    }

    /** @var bool */
    public const bool DELETES = false;

    /**
     * A removing tool that is not a DELETE but throws something away for good
     * as well (a restore over the site, a delete sent as a POST, a CDN purge):
     * it needs `confirm` like a DELETE ({@see requiresConfirmation()}).
     *
     * @var bool
     */
    public const bool CONFIRMS = false;

    /**
     * A tool that changes a project's environment variable values. The Client
     * Area asks the browser for the account's password before such a change
     * ({@see \PanelAlpha\ClientArea\Hosting\EnvFileConfirmation}); an MCP call
     * cannot give it and its key usually sits in an AI assistant's
     * configuration, so MCP is refused ({@see ENV_VALUES_REFUSED}).
     *
     * @var bool
     */
    public const bool CHANGES_ENV_VALUES = false;

    public const string ENV_VALUES_REFUSED = 'Environment variable values cannot be changed over MCP: the Client Area asks for the account password first. Change them in the Client Area. Nothing was changed.';

    /** The argument a removing tool must carry as `true` ({@see requiresConfirmation()}). */
    public const string CONFIRM_ARGUMENT = 'confirm';

    /** @var string */
    public const string SCOPE = self::PROJECT;

    /** @var bool */
    public const bool LISTED = false;

    /**
     * The line the token permission picker shows; the title when empty.
     *
     * @var string
     */
    public const string SUMMARY = '';

    /**
     * The tool as MCP describes it: `name`, `title`, `description`,
     * `inputSchema`, `annotations`.
     *
     * @return array<string, mixed>
     */
    abstract public static function definition(): array;

    /**
     * @throws UserApiRefusal
     * @throws ValidationException
     * @throws EngineValidationException
     * @throws HttpExceptionInterface
     * @throws EngineException
     * @throws EngineWriteRefusedException a change a demo panel does not send
     */
    abstract protected function call(McpToolCall $call): NativeAnswer;

    /**
     * Whether an MCP call must carry `confirm: true`: every removing DELETE,
     * and a tool marked {@see CONFIRMS}, as the Engine's own MCP requires and
     * REST asks for `{"confirm": true}`. Only MCP is gated
     * ({@see McpToolCall::$mcp}); the tool's own route is unchanged.
     */
    public static function requiresConfirmation(): bool
    {
        return static::DELETES && (static::METHOD === 'DELETE' || static::CONFIRMS);
    }

    /**
     * The tool as `tools/list` and `search_tools` describe it: its
     * {@see definition()}, and on a tool that {@see requiresConfirmation()}
     * the required `confirm` argument, so a client knows to send it.
     *
     * @return array<string, mixed>
     */
    final public static function described(): array
    {
        $definition = static::definition();
        if (! static::requiresConfirmation()) {
            return $definition;
        }
        $schema = Payload::object($definition['inputSchema'] ?? null);
        $properties = Payload::object($schema['properties'] ?? null);
        $properties[self::CONFIRM_ARGUMENT] = [
            'type' => 'boolean',
            'description' => 'Must be true. This cannot be undone: ask the user first, then call again with confirm: true.',
        ];
        $schema['type'] = 'object';
        $schema['properties'] = $properties;
        $schema['required'] = array_values(array_unique([...Payload::strings($schema['required'] ?? null), self::CONFIRM_ARGUMENT]));
        $definition['inputSchema'] = $schema;

        return $definition;
    }

    /**
     * The tool as the token permission catalogue lists it (`panel`: the panel
     * answers it).
     *
     * @return array{name: string, toolset: string, method: string, access: string, deletes: bool, summary: string, panel: true}
     */
    public static function row(): array
    {
        return [
            'name' => static::NAME,
            'toolset' => static::TOOLSET,
            'method' => static::METHOD,
            'access' => static::ACCESS,
            'deletes' => static::DELETES,
            'summary' => static::SUMMARY !== '' ? static::SUMMARY : Payload::string(static::definition()['title'] ?? null),
            'panel' => true,
        ];
    }

    /**
     * The checks {@see call()} makes of its target before it changes anything
     * (the project, the path values, the entry the call names), run without
     * the change so an MCP call that is not confirmed yet gets their refusal
     * first ({@see requiresConfirmation()}). Nothing here may write.
     *
     * @throws UserApiRefusal
     */
    protected function preflight(McpToolCall $call): void {}

    /**
     * Run the tool; whatever it cannot do is a {@see UserApiRefusal}.
     *
     * @throws UserApiRefusal
     */
    final public function answer(McpToolCall $call): NativeAnswer
    {
        if ($call->mcp && static::CHANGES_ENV_VALUES) {
            throw UserApiRefusal::forbidden(self::ENV_VALUES_REFUSED);
        }
        // `confirm` is the gate's, not the tool's: it is taken out before the
        // tool's own arguments are checked, and looked at once they and the
        // target passed. Only an MCP call is gated.
        $unconfirmed = $call->mcp && static::requiresConfirmation()
            && ($call->arguments[self::CONFIRM_ARGUMENT] ?? null) !== true;
        if (static::requiresConfirmation()) {
            $call = $call->withArguments(array_diff_key($call->arguments, [self::CONFIRM_ARGUMENT => true]));
        }
        $schema = Payload::object(static::definition()['inputSchema'] ?? null);
        if (static::ACCESS === 'write') {
            // A change with a misspelled argument would run without it: a rule
            // for every address, a token with no limit.
            ToolArguments::refuseUndeclared($schema, $call->arguments, Payload::string(static::NAME));
        }
        if ($this instanceof RouteTool) {
            // A route tool's route validates its arguments, but the tool
            // reshapes some before the route sees them (`content` into an
            // upload, `paths` into `items`, `settings` into the body), so a
            // missing or wrong-shaped one would reach the route as an empty
            // value. Those are refused first.
            ToolArguments::refuseMisshapen($schema, $call->arguments, Payload::string(static::NAME), static::SCOPE === self::PROJECT);
        } else {
            $call = $call->withArguments(ToolArguments::checked($schema, $call->arguments, Payload::string(static::NAME), static::SCOPE === self::PROJECT));
        }

        try {
            if ($unconfirmed) {
                // An unknown or foreign target, or a path value that is no
                // name, answers as such first: the gate asks only about a
                // call that would run.
                $this->preflight($call);

                throw new UserApiRefusal(422, Payload::string(static::NAME).' cannot be undone: ask the user first, then call it again with `confirm: true`. Nothing was changed.');
            }

            return $this->call($call);
        } catch (ValidationException $e) {
            throw new UserApiRefusal(422, implode(' ', Payload::strings($e->validator->errors()->all())));
        } catch (EngineValidationException $e) {
            throw new UserApiRefusal(422, $e->getMessage());
        } catch (EngineWriteRefusedException) {
            throw UserApiRefusal::forbidden(DemoMode::message());
        } catch (HttpExceptionInterface $e) {
            throw new UserApiRefusal($e->getStatusCode(), $e->getMessage() !== '' ? $e->getMessage() : 'Refused.');
        } catch (EngineRequestException $e) {
            // The Engine answered and refused the call (a 4xx): a refusal with
            // its sentence, as the Client Area shows it, not an outage. A
            // refused panel token or an Engine 5xx is an outage.
            if (EngineErrors::refusesPanelToken($e)) {
                report($e);

                throw UserApiRefusal::fromEngine($e);
            }
            if ($e->engineStatus >= 400 && $e->engineStatus < 500) {
                throw UserApiRefusal::fromEngine($e);
            }
            report($e);

            throw new UserApiRefusal(503, EngineMcpCalls::UNREACHABLE);
        } catch (EngineUnavailableException $e) {
            report($e);

            // The Engine took the call and did not answer in time: the work may
            // still be running there, so a retry could run it twice.
            throw new UserApiRefusal($e->answeredTooSlowly() ? 504 : 503, $e->answeredTooSlowly() ? EngineMcpCalls::STILL_RUNNING : EngineMcpCalls::UNREACHABLE);
        } catch (EngineException $e) {
            report($e);

            throw new UserApiRefusal(503, EngineMcpCalls::UNREACHABLE);
        }
    }

    /**
     * The MCP annotations of a tool with this access.
     *
     * @return array{readOnlyHint: bool, destructiveHint: bool, idempotentHint: bool, openWorldHint: bool}
     */
    protected static function annotations(bool $idempotent = true, bool $openWorld = false): array
    {
        return [
            'readOnlyHint' => static::ACCESS !== 'write',
            'destructiveHint' => static::DELETES,
            'idempotentHint' => $idempotent,
            'openWorldHint' => $openWorld,
        ];
    }

    /**
     * The project the router resolved for this project tool.
     */
    protected static function project(McpToolCall $call): Application
    {
        return $call->project ?? throw new \LogicException(static::NAME.' is a project tool and runs only with its project.');
    }

    /**
     * The `name` property every project tool takes.
     *
     * @return array{type: string, description: string}
     */
    protected static function projectName(): array
    {
        return ['type' => 'string', 'description' => 'The project\'s username, as project_list answers it.'];
    }
}
