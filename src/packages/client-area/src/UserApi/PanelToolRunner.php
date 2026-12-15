<?php

namespace PanelAlpha\ClientArea\UserApi;

use Illuminate\Contracts\Container\Container;
use PanelAlpha\ClientArea\Contracts\PanelUser;
use PanelAlpha\ClientArea\Contracts\ServiceDirectory;
use PanelAlpha\ClientArea\Contracts\UserApiPolicy;
use PanelAlpha\ClientArea\Models\UserApiToken;
use PanelAlpha\ClientArea\Support\DemoMode;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\Tools\McpTool;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCall;
use PanelAlpha\ClientArea\UserApi\Tools\ProjectListTool;

/**
 * Runs one of the panel's own tools for a user API call, over MCP
 * ({@see McpRouter}) and the AI Console alike: a project tool's
 * `name` must be a project the user reaches whose plan offers the API of that
 * kind and whose privileges allow the tool's access
 * ({@see UserApiAccess::assertProjectOperation()}) and the token's project
 * limit leaves in, before it runs. A token limited to some projects runs
 * no account tool but the project list, which lists only those: the others
 * read or change what reaches beyond them (a new project, the account's
 * labels, billing or shares). An account tool that names a `service_id` (a
 * new project) needs the API of that kind on the service's plan. Whether the
 * token may call
 * the tool is the caller's check, by the name its kind uses. A demo panel
 * refuses a tool that hands out a login before any other check
 * ({@see DemoMode}).
 */
final class PanelToolRunner
{
    /** The account tools a token limited to some projects may call. */
    public const array LIMITED_ACCOUNT_TOOLS = [ProjectListTool::NAME];

    public function __construct(
        private readonly Container $container,
        private readonly UserApiAccess $access,
        private readonly UserApiPolicy $policy,
        private readonly ServiceDirectory $services,
    ) {}

    /**
     * @param  class-string<McpTool>  $class
     * @param  array<string, mixed>  $arguments
     * @param  string  $kind  {@see UserApiKind::MCP} or {@see UserApiKind::REST}
     *
     * @throws UserApiRefusal
     */
    public function answer(UserApiToken $token, PanelUser $user, string $class, array $arguments, string $kind): NativeAnswer
    {
        $tool = Payload::string($class::NAME);
        // A demo panel hands out no login ({@see DemoMode}).
        if (DemoMode::refusesTool($tool)) {
            throw UserApiRefusal::forbidden(DemoMode::message());
        }
        $project = null;
        if ($class::SCOPE === McpTool::PROJECT) {
            $name = Payload::nullableString($arguments['name'] ?? null);
            if ($name === null || $name === '') {
                throw new UserApiRefusal(422, "Pass the project's username as `name` to call {$tool}.");
            }
            // A name outside the token's projects is refused as such before
            // the lookup, so another user's project reads as the token's limit,
            // as the REST key's does, not as no project.
            if (! UserApiAccess::reaches($token, $name)) {
                throw UserApiRefusal::forbidden(UserApiAccess::OUT_OF_REACH);
            }
            $project = $this->access->project($user, $name);
            $this->access->assertProjectAllowed($token, $project);
            $this->access->assertProjectOperation($user, $project, $kind, $tool, $class::area(), Payload::string($class::ACCESS));
        } elseif ($token->projects !== null && ! in_array($tool, self::LIMITED_ACCOUNT_TOOLS, true)) {
            throw UserApiRefusal::forbidden("This token is limited to some projects, so it may not call {$tool}.");
        } else {
            // Another user's service is the route's to refuse, as it is the browser's.
            $service = Payload::int($arguments['service_id'] ?? null);
            if ($service !== null && $this->services->findForUser($user, $service) !== null && ! $this->policy->enabledForService($user, $service, $kind)) {
                throw UserApiRefusal::forbidden('The API is not available on this service\'s plan.');
            }
        }

        $instance = $this->container->make($class);

        return $instance->answer(new McpToolCall($user, $token, $arguments, $project, $kind === UserApiKind::MCP));
    }
}
