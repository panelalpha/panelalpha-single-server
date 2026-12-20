<?php

namespace PanelAlpha\ClientArea\UserApi;

use Illuminate\Database\Eloquent\Model;
use PanelAlpha\ClientArea\Contracts\AccessResolver;
use PanelAlpha\ClientArea\Contracts\PanelUser;
use PanelAlpha\ClientArea\Contracts\ProjectSharing;
use PanelAlpha\ClientArea\Contracts\ServiceReadGate;
use PanelAlpha\ClientArea\Contracts\ServiceStatusGate;
use PanelAlpha\ClientArea\Contracts\UserActionGate;
use PanelAlpha\ClientArea\Contracts\UserApiPolicy;
use PanelAlpha\ClientArea\Contracts\UserApiSwitches;
use PanelAlpha\ClientArea\Mcp\McpProjectScope;
use PanelAlpha\ClientArea\Mcp\McpTurnedOff;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\UserApiToken;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * The one place that decides whether a user API call may go on:
 *
 * 1. the token is valid (digest, not revoked or expired), its user exists and
 *    is active, the kind is on for the user ({@see UserApiPolicy}), and the
 *    user need not first change their password or set up the forced 2FA
 *    ({@see UserActionGate});
 * 2. the token's `permissions` name the operation (null: every one);
 * 3. the operation is one of the panel's own ({@see UserApiCatalogue}): no
 *    call is passed on to an Engine;
 * 4. the project is in the user's reach (own and accepted shares, never the
 *    panel's own, {@see McpProjectScope}), the kind is on for its plan,
 *    the user's privileges on it allow the operation ({@see ApiPrivilegeMap}),
 *    and its service is active ({@see ServiceStatusGate}), for a read as
 *    for a change; nothing of a project whose service is suspended or
 *    cancelled is read ({@see ServiceReadGate}).
 */
final class UserApiAccess
{
    /** A project outside the token's projects, as the API document words it for a key. */
    public const string OUT_OF_REACH = 'This token may not reach that project.';

    /** The panel-wide REST switch is off. */
    public const string REST_OFF = 'The REST API is turned off in Settings.';

    /** `%s` the tool a token limited to some projects may not call. */
    public const string PROJECT_LIMITED = 'This token is limited to some projects, so it may not call %s.';

    public function __construct(
        private readonly UserApiTokens $tokens,
        private readonly UserApiPolicy $policy,
        private readonly McpProjectScope $scope,
        private readonly AccessResolver $access,
        private readonly ProjectSharing $sharing,
        private readonly ServiceStatusGate $status,
        private readonly UserActionGate $userActions,
        private readonly UserApiSwitches $switches,
        private readonly ServiceReadGate $reads,
    ) {}

    /**
     * The token and user a bearer is, or null when the panel refuses it with
     * a 401.
     *
     * @return array{token: UserApiToken, user: PanelUser}|null
     */
    public function authenticate(?string $bearer, string $kind): ?array
    {
        $token = $this->tokens->authenticate($bearer, $kind);

        return $token === null ? null : $this->of($token);
    }

    /**
     * A usable token with its user, or null when the user is gone or no
     * longer active.
     *
     * @return array{token: UserApiToken, user: PanelUser}|null
     */
    public function of(UserApiToken $token): ?array
    {
        $user = self::user($token->user_id);
        if ($user === null || ! $this->policy->active($user)) {
            return null;
        }

        return ['token' => $token, 'user' => $user];
    }

    /**
     * Whether each kind is on for the user: the policy, and the panel-wide
     * switch that refuses every key call of the kind while it is off.
     *
     * @return array{rest: array{enabled: bool}, mcp: array{enabled: bool}}
     */
    public function status(PanelUser $user): array
    {
        return [
            'rest' => ['enabled' => $this->policy->enabled($user, UserApiKind::REST) && $this->switches->on(UserApiKind::REST)],
            'mcp' => ['enabled' => $this->policy->enabled($user, UserApiKind::MCP) && $this->switches->on(UserApiKind::MCP)],
        ];
    }

    /**
     * Why no key or OAuth token of the kind may be made for the user now, or
     * null when one may: a panel-wide switch that is off (it would refuse
     * every call of the key, which would start working once the switch is
     * on), else the policy's reason.
     */
    public function issueRefusal(PanelUser $user, string $kind): ?string
    {
        if (! $this->switches->on($kind)) {
            return $kind === UserApiKind::MCP ? McpTurnedOff::MESSAGE : self::REST_OFF;
        }

        return $this->policy->refusal($user, $kind);
    }

    /**
     * @throws UserApiRefusal when the kind is off for the user, or the user
     *                        must first change their password or set up the forced 2FA
     */
    public function assertEnabled(PanelUser $user, string $kind): void
    {
        $reason = $this->policy->refusal($user, $kind);
        if ($reason !== null) {
            throw UserApiRefusal::forbidden($reason);
        }

        // A token does not get around what the user must do first.
        $pending = $this->pendingAction($user);
        if ($pending !== null) {
            throw UserApiRefusal::forbidden($pending);
        }
    }

    /**
     * What the user must do in the Client Area before any token of theirs
     * works (change the password, set up the forced 2FA), as the 403 message;
     * null when nothing.
     */
    public function pendingAction(PanelUser $user): ?string
    {
        return $this->userActions->refusal($user);
    }

    /**
     * Whether the token's permissions name the operation (null: every one).
     */
    public function permits(UserApiToken $token, string $operation): bool
    {
        return $token->permissions === null || in_array($operation, Payload::strings($token->permissions), true);
    }

    /**
     * @throws UserApiRefusal when the token's permissions leave the operation out
     */
    public function assertPermitted(UserApiToken $token, string $operation): void
    {
        if (! $this->permits($token, $operation)) {
            throw UserApiRefusal::forbidden("This token may not call {$operation}.");
        }
    }

    /**
     * The user's project by its Engine username.
     *
     * @throws UserApiRefusal 404 when the user reaches no such project, 409 when two servers have one by that name
     */
    public function project(PanelUser $user, string $username): Application
    {
        $matches = array_values(array_filter(
            $this->scope->reachable($user),
            static fn (Application $application): bool => (string) $application->engine_username === $username,
        ));

        if ($matches === []) {
            throw UserApiRefusal::notFound('You have no project by that name.');
        }
        if (count($matches) > 1) {
            throw new UserApiRefusal(409, 'Two of your projects on different servers have that name.');
        }

        return $matches[0];
    }

    /**
     * @throws UserApiRefusal when the token is limited to other projects
     */
    public function assertProjectAllowed(UserApiToken $token, Application $application): void
    {
        if (! self::reaches($token, (string) $application->engine_username)) {
            throw UserApiRefusal::forbidden(self::OUT_OF_REACH);
        }
    }

    /**
     * A token limited to some projects calls nothing that reaches beyond them,
     * such as a tool that makes a new project; a browser session has no token.
     *
     * @throws UserApiRefusal
     */
    public static function assertNotProjectLimited(?UserApiToken $token, string $tool): void
    {
        if ($token !== null && $token->projects !== null) {
            throw UserApiRefusal::forbidden(sprintf(self::PROJECT_LIMITED, $tool));
        }
    }

    /**
     * Whether the token's project limit (null: none) leaves the project in.
     */
    public static function reaches(UserApiToken $token, string $username): bool
    {
        return $token->projects === null || in_array($username, Payload::strings($token->projects), true);
    }

    /**
     * Whether the user owns the project (not a share).
     */
    public function owns(PanelUser $user, Application $application): bool
    {
        return $this->sharing->describe($application, $user)['owned'];
    }

    /**
     * The project checks of step 4 for one operation.
     *
     * @throws UserApiRefusal
     */
    public function assertProjectOperation(PanelUser $user, Application $application, string $kind, string $operation, string $area, string $access): void
    {
        if (! $this->policy->enabledForProject($user, $application, $kind)) {
            throw UserApiRefusal::forbidden('The API is not available on this project\'s plan.');
        }

        $privileges = $this->access->privileges($user, $application);
        if (! ApiPrivilegeMap::allows($area, $access, $privileges, $this->owns($user, $application))) {
            throw UserApiRefusal::forbidden("Your access to this project does not allow {$operation}.");
        }

        // A project of a service that is not active is out of the API's reach,
        // reads included: its owner's API goes off with the service, and a
        // user it is shared with must not keep reading and exporting it. The
        // Client Area keeps showing it, as the old panel did.
        $refusal = $this->status->projectRefusal($application)
            ?? $this->reads->projectReadRefusal($application);
        if ($refusal !== null) {
            throw UserApiRefusal::forbidden($refusal);
        }
    }

    private static function user(int $userId): ?PanelUser
    {
        /** @var class-string<Model> $model */
        $model = config('auth.providers.users.model');
        $user = $model::query()->find($userId);

        return $user instanceof PanelUser ? $user : null;
    }
}
