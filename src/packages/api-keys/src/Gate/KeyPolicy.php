<?php

namespace PanelAlpha\ApiKeys\Gate;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * What an application says about the keys of one owner model
 * ({@see KeyPolicies}): where the owner is signed in, which routes a key
 * reaches at all, the project a route acts on, its own checks, and its log.
 * Everything the gate decides from the key itself (the surface, the IP
 * allowlist, the operation and project limits) is the gate's, the same for
 * every application.
 */
interface KeyPolicy
{
    /**
     * What {@see projectOf()} answers for a route that names a project the
     * owner does not have (another user's, or none at all): it is no
     * project's name, so a key limited to some projects is told it may not
     * reach that project, not that it may not call the operation.
     */
    public const string FOREIGN_PROJECT = '';

    /** The guard the key's owner is signed in to for the call. */
    public function guard(): string;

    /**
     * Whether the route is the MCP server: the gate checks the key at that
     * door only (its surface, address and the application's own checks),
     * and the server checks each tool.
     */
    public function isMcpDoor(Request $request): bool;

    /**
     * Whether a key reaches the route at all: deny by default, so a route
     * the application has not offered to keys is refused, whatever the key.
     */
    public function reaches(Request $request): bool;

    /**
     * The project the route acts on for the key's owner, as `project:`
     * abilities name it; {@see self::FOREIGN_PROJECT} when it names one the
     * owner does not have; null when it acts on none.
     */
    public function projectOf(Request $request, Model $owner): ?string;

    /**
     * Whether a key limited to some projects may still call an operation that
     * acts on no project (the project list).
     */
    public function projectFree(string $operation): bool;

    /**
     * The application's own reason to refuse the call (its switches, the
     * owner's state, a plan), or null.
     */
    public function refusal(Request $request, KeyCall $call): ?string;

    /**
     * Log the call: `$response` is the route's answer, or null when the gate
     * refused it with `$status` and `$refusal`.
     */
    public function record(Request $request, KeyCall $call, ?Response $response, int $status, ?string $refusal, int $durationMs): void;
}
