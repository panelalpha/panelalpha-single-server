<?php

namespace PanelAlpha\ClientArea\Contracts;

use PanelAlpha\ClientArea\Models\Application;

/**
 * Whether a user may use the panel's own API (`<panel>/api` with a key for
 * `rest`, `<panel>/mcp` for `mcp`, {@see \PanelAlpha\ClientArea\UserApi\UserApiKind}).
 *
 * The default turns it off for everyone but the Community owner's MCP: that
 * owner reaches the Engine's REST API through its own stack.
 */
interface UserApiPolicy
{
    /**
     * The kind is on for the user at all (the user's token management and
     * the panel-wide calls).
     */
    public function enabled(PanelUser $user, string $kind): bool;

    /**
     * Why the kind is not on for the user, as the 403 message; null when it is
     * on. Names the operator's switch when one is the reason, so the caller
     * knows what to act on.
     */
    public function refusal(PanelUser $user, string $kind): ?string;

    /**
     * The kind is on for a call on this project (the plan of the service the
     * project belongs to).
     */
    public function enabledForProject(PanelUser $user, Application $application, string $kind): bool;

    /**
     * The kind is on for a project created on this service of the user.
     */
    public function enabledForService(PanelUser $user, int $serviceId, string $kind): bool;

    /**
     * The user may still sign in (not archived).
     */
    public function active(PanelUser $user): bool;
}
