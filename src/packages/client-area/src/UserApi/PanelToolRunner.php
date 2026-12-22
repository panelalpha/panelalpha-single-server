<?php

namespace PanelAlpha\ClientArea\UserApi;

use Illuminate\Contracts\Container\Container;
use PanelAlpha\ClientArea\Contracts\PanelUser;
use PanelAlpha\ClientArea\Contracts\ServiceDirectory;
use PanelAlpha\ClientArea\Contracts\UserApiPolicy;
use PanelAlpha\ClientArea\Http\RequestActivity;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\UserApiToken;
use PanelAlpha\ClientArea\Services\HostingService;
use PanelAlpha\ClientArea\Support\DemoMode;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\Tools\McpTool;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCall;
use PanelAlpha\ClientArea\UserApi\Tools\ProjectToolRoutes;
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
        private readonly RequestActivity $activity,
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
        $project = $class::SCOPE === McpTool::PROJECT
            ? $this->checkedProject($token, $user, $class, $arguments, $kind)
            : null;
        $service = $project === null ? $this->checkedAccountTool($token, $user, $tool, $arguments, $kind) : null;

        $instance = $this->container->make($class);
        $answer = $instance->answer(new McpToolCall($user, $token, $arguments, $project, $kind === UserApiKind::MCP));
        if ($kind === UserApiKind::MCP) {
            $this->logWrite($user, $class, $project, $answer);
        }

        return self::onServiceServer($answer, $service);
    }

    /**
     * An account tool's answer on the user's service it named is logged under
     * that service's server rather than as a call across servers.
     */
    private static function onServiceServer(NativeAnswer $answer, ?HostingService $service): NativeAnswer
    {
        if ($answer->engineId !== 0 || $service?->serverId === null) {
            return $answer;
        }

        return new NativeAnswer($answer->data, $answer->status, $service->serverId, $answer->project);
    }

    /**
     * A change made over MCP by a tool with a route of its own (an Engine
     * operation, a task) goes in the activity log as that route logs it; a
     * route tool replays its route, which logs itself.
     *
     * @param  class-string<McpTool>  $class
     */
    private function logWrite(PanelUser $user, string $class, ?Application $project, NativeAnswer $answer): void
    {
        $action = ProjectToolRoutes::activityOf($class);
        if ($action === null || Payload::string($class::METHOD) === 'GET' || $answer->status < 200 || $answer->status >= 300) {
            return;
        }

        $this->activity->record(request(), $action, $user->getAuthIdentifier(), $project?->id, ['tool' => Payload::string($class::NAME)]);
    }

    /**
     * The project a project tool's `name` names, once the token reaches it and
     * the user's privileges allow the tool there.
     *
     * @param  class-string<McpTool>  $class
     * @param  array<string, mixed>  $arguments
     *
     * @throws UserApiRefusal
     */
    private function checkedProject(UserApiToken $token, PanelUser $user, string $class, array $arguments, string $kind): Application
    {
        $tool = Payload::string($class::NAME);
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

        return $project;
    }

    /**
     * An account tool: a token limited to some projects runs only the project
     * list, and a `service_id` needs the API of the kind on its plan. The
     * user's service it names, if any.
     *
     * @param  array<string, mixed>  $arguments
     *
     * @throws UserApiRefusal
     */
    private function checkedAccountTool(UserApiToken $token, PanelUser $user, string $tool, array $arguments, string $kind): ?HostingService
    {
        if ($token->projects !== null && ! in_array($tool, self::LIMITED_ACCOUNT_TOOLS, true)) {
            throw UserApiRefusal::forbidden(sprintf(UserApiAccess::PROJECT_LIMITED, $tool));
        }
        // Another user's service is the route's to refuse, as it is the browser's.
        $serviceId = Payload::int($arguments['service_id'] ?? null);
        $service = $serviceId === null ? null : $this->services->findForUser($user, $serviceId);
        if ($service !== null && ! $this->policy->enabledForService($user, $service->id, $kind)) {
            throw UserApiRefusal::forbidden('The API is not available on this service\'s plan.');
        }

        return $service;
    }
}
