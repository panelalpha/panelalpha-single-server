<?php

namespace PanelAlpha\ApiKeys\Gate;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\Contracts\HasApiTokens;
use PanelAlpha\ApiKeys\Abilities;
use PanelAlpha\ApiKeys\ApiKey;
use PanelAlpha\ApiKeys\ApiKeys;
use PanelAlpha\ApiKeys\IpAllowlist;
use PanelAlpha\ApiKeys\Operation;
use Symfony\Component\HttpFoundation\Response;

/**
 * The one gate of every API key, in the application's `api` middleware group
 * so no route is left out ({@see \PanelAlpha\ApiKeys\ApiKeysServiceProvider}).
 *
 * A request without a key, with a key of an owner that has no {@see KeyPolicy},
 * or made in-process ({@see RouteCall}) goes on as it came: the route's own
 * `auth` decides. A key on the MCP server's route ({@see KeyPolicy::isMcpDoor()})
 * is checked only at that door; the server checks each tool.
 *
 * Any other call with a key is checked in this order, refused with the reason
 * as `message`:
 *
 * 1. the key is neither revoked nor expired (401);
 * 2. it works on the REST API (`api`, {@see Abilities});
 * 3. the caller's address is in the key's allowlist ({@see IpAllowlist});
 * 4. the application offers the route to keys at all ({@see KeyPolicy::reaches()});
 * 5. the key's operation limit names the route's operation ({@see Operation});
 * 6. a key limited to some projects names the route's project, or the
 *    operation is one that acts on no project and the application lets such
 *    a key call it;
 *    a route marked {@see EVERY_KEY} (the API's own description) skips 5 and 6;
 * 7. the application's own checks ({@see KeyPolicy::refusal()}).
 *
 * A REST call that passes is then rate limited per key ({@see PER_KEY_PER_MINUTE})
 * and per address ({@see PER_IP_PER_MINUTE}); refused calls count against neither.
 * The key's owner is then signed in for this request only and the route runs as
 * for a browser. Every call, refused or answered, goes to the policy's log.
 *
 * Implements {@see AuthenticatesRequests} so Laravel's middleware priority
 * keeps it ahead of `auth`.
 */
final class ApiKeyGate implements AuthenticatesRequests
{
    /** The request attribute holding the call's {@see KeyCall}. */
    public const string CALL = 'api-keys.call';

    /** The request attribute marking a call made in-process ({@see RouteCall}). */
    public const string IN_PROCESS = 'api-keys.in-process';

    public const string REVOKED = 'This key has been revoked or has expired.';

    public const string NOT_REST = 'This key is not for the REST API.';

    public const string NOT_MCP = 'This key is not for MCP.';

    public const string IP_REFUSED = 'This IP address may not use this key.';

    public const string NOT_OFFERED = 'This is not available to API keys.';

    public const string TOO_MANY = 'Too many calls; try again in a minute.';

    /** REST calls a minute for each key. */
    public const int PER_KEY_PER_MINUTE = 120;

    /** REST calls a minute for each address, whichever keys it uses. */
    public const int PER_IP_PER_MINUTE = 300;

    /**
     * The route default that opens a route to every key of the surface,
     * whatever operations or projects it is limited to: the API's own
     * description, which a key needs before it can call anything.
     */
    public const string EVERY_KEY = 'api-keys.every-key';

    /**
     * The key call a request came in with, once the gate let it through;
     * null for a browser's call.
     */
    public static function callOf(Request $request): ?KeyCall
    {
        return self::asCall($request->attributes->get(self::CALL));
    }

    private static function asCall(mixed $call): ?KeyCall
    {
        return $call instanceof KeyCall ? $call : null;
    }

    public function __construct(
        private readonly KeyPolicies $policies,
        private readonly ApiKeys $keys,
        private readonly AuthFactory $auth,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        if ($request->attributes->get(self::IN_PROCESS) === true || ! $route instanceof Route) {
            return $next($request);
        }

        $key = $this->keys->find($request->bearerToken());
        $owner = $key?->tokenable;
        $policy = $owner instanceof Model ? $this->policies->for($owner) : null;
        if ($key === null || ! $owner instanceof Model || $policy === null) {
            return $next($request);
        }

        $started = hrtime(true);
        $mcp = $policy->isMcpDoor($request);
        $call = new KeyCall($key, $owner, Abilities::of($key), Operation::of($route, $request->getMethod()), $mcp ? null : $policy->projectOf($request, $owner));
        $request->attributes->set(self::CALL, $call);

        [$status, $refusal] = $mcp ? $this->doorRefusal($request, $policy, $call) : $this->refusal($request, $policy, $call);
        if ($refusal !== null) {
            $policy->record($request, $call, null, $status, $refusal, self::since($started));

            return response()->json(['message' => $refusal], $status, $status === 401 ? ['WWW-Authenticate' => 'Bearer'] : []);
        }

        $full = $mcp ? null : self::throttle($request, $key);
        if ($full !== null) {
            $policy->record($request, $call, null, 429, self::TOO_MANY, self::since($started));

            // The limit of the bucket that is full: the address's when the key still had calls left.
            return response()->json(['message' => self::TOO_MANY], 429, [
                'Retry-After' => (string) $full['wait'],
                'X-RateLimit-Limit' => (string) $full['limit'],
                'X-RateLimit-Remaining' => '0',
            ]);
        }

        $this->keys->touch($key);
        if ($owner instanceof HasApiTokens) {
            $owner->withAccessToken($key);
        }
        $guard = $this->auth->guard($policy->guard());
        if ($owner instanceof Authenticatable && method_exists($guard, 'setUser')) {
            $guard->setUser($owner);
        }
        $this->auth->shouldUse($policy->guard());

        try {
            $response = $next($request);
        } finally {
            // Signed in for this call only, also in a worker that serves the next.
            if (method_exists($guard, 'forgetUser')) {
                $guard->forgetUser();
            }
        }
        if (! $mcp) {
            $response->headers->set('X-RateLimit-Limit', (string) self::PER_KEY_PER_MINUTE);
            $response->headers->set('X-RateLimit-Remaining', (string) RateLimiter::remaining(self::keyBucket($key), self::PER_KEY_PER_MINUTE));
            // The MCP server logs each tool call itself.
            $policy->record($request, $call, $response, $response->getStatusCode(), null, self::since($started));
        }

        return $response;
    }

    /**
     * Why a call of the MCP server's route is refused at its door: the key is
     * usable, works on MCP, from an allowed address, and the application lets
     * it in. Each tool call is the server's to check.
     *
     * @return array{0: int, 1: string|null}
     */
    private function doorRefusal(Request $request, KeyPolicy $policy, KeyCall $call): array
    {
        return self::keyRefusal($request, $call, Abilities::MCP, self::NOT_MCP)
            ?? self::policyRefusal($request, $policy, $call);
    }

    /**
     * @return array{0: int, 1: string|null}
     */
    private function refusal(Request $request, KeyPolicy $policy, KeyCall $call): array
    {
        $refusal = self::keyRefusal($request, $call, Abilities::API, self::NOT_REST);
        if ($refusal !== null) {
            return $refusal;
        }
        if (! $policy->reaches($request)) {
            return [403, self::NOT_OFFERED];
        }
        $everyKey = $request->route()?->defaults[self::EVERY_KEY] ?? false;
        if ($everyKey !== true && ! $call->abilities->allowsOperation($call->operation)) {
            return [403, "This key may not call {$call->operation}."];
        }
        $projects = $everyKey === true ? null : $call->abilities->projects();
        if ($projects !== null) {
            if ($call->project === null && ! $policy->projectFree($call->operation)) {
                return [403, "This key is limited to some projects, so it may not call {$call->operation}."];
            }
            if ($call->project !== null && ! in_array($call->project, $projects, true)) {
                return [403, 'This key may not reach that project.'];
            }
        }

        return self::policyRefusal($request, $policy, $call);
    }

    /**
     * Why the key itself may not make the call on `$surface`, whatever the
     * route: it is revoked or expired, does not work on that surface, or the
     * caller's address is not in its allowlist.
     *
     * @return array{0: int, 1: string}|null
     */
    private static function keyRefusal(Request $request, KeyCall $call, string $surface, string $notOnSurface): ?array
    {
        if (! $call->key->isUsable()) {
            return [401, self::REVOKED];
        }
        if (! $call->abilities->onSurface($surface)) {
            return [403, $notOnSurface];
        }
        if (! IpAllowlist::allows($request->ip(), IpAllowlist::parse($call->key->allowed_ips))) {
            return [403, self::IP_REFUSED];
        }

        return null;
    }

    /**
     * The application's own last word ({@see KeyPolicy::refusal()}).
     *
     * @return array{0: int, 1: string|null}
     */
    private static function policyRefusal(Request $request, KeyPolicy $policy, KeyCall $call): array
    {
        $refusal = $policy->refusal($request, $call);

        return [$refusal === null ? 200 : 403, $refusal];
    }

    /**
     * Counts the call against its key's and its address's buckets; when
     * either is full, the seconds to wait and that bucket's limit, else null.
     *
     * @return array{wait: int, limit: int}|null
     */
    private static function throttle(Request $request, ApiKey $key): ?array
    {
        $buckets = [
            self::keyBucket($key) => self::PER_KEY_PER_MINUTE,
            'api-keys:ip:'.($request->ip() ?? 'unknown') => self::PER_IP_PER_MINUTE,
        ];
        foreach ($buckets as $bucket => $limit) {
            if (RateLimiter::tooManyAttempts($bucket, $limit)) {
                return ['wait' => max(1, RateLimiter::availableIn($bucket)), 'limit' => $limit];
            }
        }
        foreach (array_keys($buckets) as $bucket) {
            RateLimiter::hit($bucket, 60);
        }

        return null;
    }

    private static function keyBucket(ApiKey $key): string
    {
        return 'api-keys:key:'.$key->id;
    }

    private static function since(int $started): int
    {
        return intdiv(hrtime(true) - $started, 1000000);
    }
}
