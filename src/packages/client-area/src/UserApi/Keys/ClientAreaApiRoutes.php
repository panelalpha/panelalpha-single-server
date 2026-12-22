<?php

namespace PanelAlpha\ClientArea\UserApi\Keys;

use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use PanelAlpha\ApiKeys\Operation;
use PanelAlpha\ClientArea\Access\PlanFeature;
use PanelAlpha\ClientArea\Contracts\ApplicationRepository;
use PanelAlpha\ClientArea\Contracts\HomeResellerBranding;
use PanelAlpha\ClientArea\Contracts\PlanFeatures;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCatalogue;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * The Client Area's REST API: the very `/api` routes the Client Area's own
 * pages call, offered to a user's `rest` key as they are, so a script and
 * the browser get the same operations, answers, privileges and validation.
 *
 * A route is offered when it is a signed-in Client Area route (the `api`
 * stack with `auth` on the default guard; the Admin Area's run on its own
 * guard and are never one) and not one a key must never call
 * ({@see NEVER}, {@see McpToolCatalogue::excludedRoutes()}): signing in and
 * the account's own security, the keys themselves, the OAuth consent, a
 * password the browser confirms. Everything else, a route added tomorrow
 * included, is offered.
 *
 * The project a route acts on is the one its {@see PROJECT_PARAMETERS} names
 * by its panel id.
 *
 * The API's own description ({@see DESCRIPTION}) is offered to keys too, but
 * is no operation a key is limited to: {@see all()} leaves it out.
 */
final class ClientAreaApiRoutes
{
    /** Route parameters that name a project by its panel id. */
    public const array PROJECT_PARAMETERS = ['application', 'instanceId', 'accountId'];

    /** The project list: the one operation a key limited to some projects calls beyond them, filtered to them. */
    public const string PROJECT_LIST_ROUTE = 'client-area.projects.index';

    /** The catalogue and the OpenAPI document: every key reads them ({@see \PanelAlpha\ApiKeys\Gate\ApiKeyGate::EVERY_KEY}). */
    public const array DESCRIPTION = ['user-api.catalogue', 'user-api.openapi'];

    /** The Reseller Area's operations: a reseller's alone (the others answer 404). */
    public const string RESELLER_PATHS = '/reseller/';

    public const string SIGN_IN = 'Signing in, the session and the account\'s own security are the user\'s, in the browser.';

    /**
     * Client Area routes no key calls, by name.
     *
     * @var array<string, string> route name => reason
     */
    public const array NEVER = [
        'password.confirm' => self::SIGN_IN,
        'password.confirmed-status' => self::SIGN_IN,
        'two-factor.confirm' => self::SIGN_IN,
        'two-factor.enable' => self::SIGN_IN,
        'two-factor.disable' => self::SIGN_IN,
        'two-factor.qr-code' => self::SIGN_IN,
        'two-factor.recovery-codes' => self::SIGN_IN,
        'two-factor.recovery-codes.store' => self::SIGN_IN,
        'two-factor.recovery-codes.pending' => self::SIGN_IN,
        'two-factor.recovery-codes.pending.store' => self::SIGN_IN,
        'two-factor.secret-key' => self::SIGN_IN,
        'user-password.update' => self::SIGN_IN,
        'account.email_update' => self::SIGN_IN,
        'account.device.forget' => self::SIGN_IN,
        'account.device.logout' => self::SIGN_IN,
        'account.device.list' => self::SIGN_IN,
        'client-area.projects.wordpress.secrets_reveal' => 'It needs the user\'s password confirmed in the browser.',
        'client-area.hosting.env_file.confirm' => 'The browser\'s confirmation before it shows an env value; a key reads the values with the env file itself.',
        'client-area.hosting.env_file.reveal' => 'One masked env value for the browser; a key reads the values with the env file itself.',
    ];

    /**
     * Client Area routes no key calls, by URI (routes without a name).
     *
     * @var array<string, string> URI => reason
     */
    public const array NEVER_URIS = [
        'api/logout' => self::SIGN_IN,
        'api/broadcasting/auth' => 'The Client Area\'s live-update channel, not a feature.',
    ];

    public function __construct(
        private readonly Router $router,
        private readonly ApplicationRepository $applications,
        private readonly McpToolCatalogue $tools,
        private readonly HomeResellerBranding $resellers,
    ) {}

    public function offers(Route $route): bool
    {
        if (! str_starts_with($route->uri(), 'api/')) {
            return false;
        }
        $name = $route->getName();
        $excluded = $name !== null && ! in_array($name, self::DESCRIPTION, true) && array_key_exists($name, $this->tools->excludedRoutes());
        if ($name !== null && (array_key_exists($name, self::NEVER) || $excluded)) {
            return false;
        }
        if (array_key_exists($route->uri(), self::NEVER_URIS)) {
            return false;
        }

        $middleware = $route->gatherMiddleware();
        $signedIn = false;
        foreach ($middleware as $entry) {
            if (! is_string($entry)) {
                continue;
            }
            if (str_contains($entry, 'RequirePassword') || $entry === 'password.confirm') {
                return false;
            }
            if (in_array($entry, ['auth', 'auth:web', Authenticate::class, Authenticate::class.':web'], true)) {
                $signedIn = true;
            }
        }

        return $signedIn && in_array('api', $middleware, true);
    }

    /**
     * Every offered route, with its operation, by operation; for a caller,
     * only the ones their account can use (no Reseller Area but a reseller's).
     *
     * @return array<string, Route> operation => route
     */
    public function all(?Authenticatable $caller = null): array
    {
        return $this->offered($this->reachesResellerArea($caller));
    }

    /**
     * Every route a panel on `$plan` (a {@see PlanFeatures} plan) offers to
     * keys, with its operation, by operation, whoever calls: the Reseller Area
     * only where the plan has resellers ({@see PlanFeature::MULTI_SERVER}).
     *
     * @return array<string, Route> operation => route
     */
    public function onPlan(string $plan): array
    {
        return $this->offered(PlanFeature::offers($plan, PlanFeature::MULTI_SERVER));
    }

    /**
     * @return array<string, Route> operation => route
     */
    private function offered(bool $reseller): array
    {
        $offered = [];
        foreach ($this->router->getRoutes()->getRoutes() as $route) {
            if (! $this->offers($route) || in_array($route->getName(), self::DESCRIPTION, true)) {
                continue;
            }
            foreach ($route->methods() as $method) {
                if ($method === 'HEAD') {
                    continue;
                }
                $operation = Operation::of($route, $method);
                if (! $reseller && str_contains($operation, ' '.self::RESELLER_PATHS)) {
                    continue;
                }
                $offered[$operation] ??= $route;
            }
        }
        ksort($offered, SORT_STRING);

        return $offered;
    }

    /** Whether the caller reaches the Reseller Area (a reseller); with no caller, every operation is described. */
    public function reachesResellerArea(?Authenticatable $caller): bool
    {
        return $caller === null || $this->resellers->forUser($caller, [])['reseller_settings'] !== null;
    }

    /** Whether the named route is one of the Reseller Area's, which answer 404 to anyone but a reseller. */
    public function isResellerRoute(?string $name): bool
    {
        $route = $name === null ? null : $this->router->getRoutes()->getByName($name);
        if ($route === null) {
            return false;
        }

        foreach ($route->methods() as $method) {
            return str_contains(Operation::of($route, $method), ' '.self::RESELLER_PATHS);
        }

        return false;
    }

    /**
     * Whether an operation's path acts on one project (it names one by its
     * panel id).
     */
    public static function isProjectPath(string $path): bool
    {
        foreach (self::PROJECT_PARAMETERS as $parameter) {
            if (str_contains($path, '{'.$parameter.'}')) {
                return true;
            }
        }

        return false;
    }

    /**
     * The user's project a call of the route acts on, by its panel id; null
     * for none, or for one that is not the user's (the route refuses that
     * itself).
     */
    public function projectOf(Route $route, Authenticatable $user): ?Application
    {
        foreach (self::PROJECT_PARAMETERS as $parameter) {
            if (! $route->hasParameter($parameter)) {
                continue;
            }
            $value = $route->parameter($parameter);
            if ($value instanceof Application) {
                return $value;
            }
            $id = $value instanceof Model ? Payload::int($value->getKey()) : Payload::int($value);

            if ($id === null) {
                return null;
            }
            try {
                return $this->applications->findForUser($user, $id);
            } catch (ModelNotFoundException|HttpExceptionInterface) {
                return null;
            }
        }

        return null;
    }
}
