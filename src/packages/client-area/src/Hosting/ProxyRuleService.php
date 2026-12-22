<?php

namespace PanelAlpha\ClientArea\Hosting;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Contracts\AccessResolver;
use PanelAlpha\ClientArea\Contracts\ApplicationRepository;
use PanelAlpha\ClientArea\Contracts\ServiceDirectory;
use PanelAlpha\ClientArea\Services\HostingService;
use PanelAlpha\EngineClient\Contracts\EngineResolver;
use PanelAlpha\EngineClient\Api\ProxyRulesApi;
use PanelAlpha\EngineClient\Exceptions\EngineUnavailableException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * Engine-wide proxy routing, filtered to the user's projects. The Engine serves
 * `E/proxy-rules` over every project, so a client must only ever see and touch
 * rules of its own projects; under `/services/{service}/…` only the rules of
 * that service's projects count.
 */
final class ProxyRuleService
{
    /** The Engine's duplicate-rule message (`ProxyRuleDuplicate`). */
    private const ENGINE_DUPLICATE_RULE = 'A rule with the same transport, port, and server_name already exists';

    /** The webserver's own ports: a client's http rule may share them, nothing else below 1024. */
    public const array WEBSERVER_PORTS = [80, 443];

    /** The lowest port a client's tcp/udp rule, or an http rule off the webserver's ports, may listen on. */
    public const int FIRST_CLIENT_PORT = 1024;

    public const string PRIVILEGED_PORT = 'Choose a port from 1024 to 65535: the ports below 1024 belong to the server (an http rule may also use 80 or 443).';

    /** How often a write the Engine answered too slowly is looked for in its rule list. */
    public const int LOOKUPS = 3;

    public const int LOOKUP_TIMEOUT_SECONDS = 4;

    public const int LOOKUP_PAUSE_SECONDS = 2;

    public function __construct(
        private readonly ApplicationRepository $applications,
        private readonly AccessResolver $access,
        private readonly ServiceDirectory $services,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function list(Authenticatable $user, ?HostingService $service = null): array
    {
        // The Engine-wide list is read from the default Engine; a rule is owned
        // when the same project exists on that Engine.
        $usernames = $this->usernames($user, $this->defaultEngineId(), $service);

        return array_values(array_filter(
            $this->api()->all(),
            fn (array $rule) => $this->owned($rule, $usernames),
        ));
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function create(Authenticatable $user, array $params, ?HostingService $service = null): void
    {
        // The owner is the project whose engine username the rule proxies.
        $owner = trim(Payload::string($params['upstream_host'] ?? ''));
        $application = $this->applicationForUsername($user, $owner, $this->defaultEngineId(), $service);
        $this->assertPrivilege($user, $application);
        // A stream rule answers on its listen port alone: the Engine drops a
        // server name it is given, so none is checked or sent.
        if (($params['transport'] ?? null) !== 'http') {
            unset($params['server_name']);
        }
        $this->assertServerName($application, $params['server_name'] ?? null);
        // The Engine compares names case-sensitively when it looks for a duplicate.
        $serverName = Payload::nullableString($params['server_name'] ?? null);
        if ($serverName !== null) {
            $params['server_name'] = strtolower(trim($serverName));
        }
        self::assertClientPort(Payload::string($params['transport'] ?? ''), Payload::int($params['listen_port'] ?? null) ?? 0);

        unset($params['username']);

        $sent = $params + ['username' => $owner, 'owner_scope' => 'user'];
        try {
            $this->write(
                $application,
                static fn (ProxyRulesApi $api) => $api->create($sent),
                static fn (array $rules): bool => self::listsCreated($rules, $sent),
            );
        } catch (EngineValidationException $e) {
            throw $this->duplicateRefusal($e, $params) ?? $e;
        }
    }

    /**
     * The Engine refuses a second enabled rule on a name and port another rule
     * holds, naming its fields; the CA shows the address and what to do
     * instead. Any other Engine refusal passes as it is.
     *
     * @param  array<string, mixed>  $params
     */
    private function duplicateRefusal(EngineValidationException $e, array $params): ?ValidationException
    {
        $messages = $e->errors['listen_port'] ?? [];
        if (! in_array(self::ENGINE_DUPLICATE_RULE, $messages, true)) {
            return null;
        }

        $port = Payload::int($params['listen_port'] ?? null) ?? 0;
        $name = trim(Payload::string($params['server_name'] ?? ''));

        return ValidationException::withMessages(['listen_port' => [$name !== ''
            ? "{$name} already has a public URL on port {$port}. Choose another port, or remove that URL first."
            : "Port {$port} is already in use by another rule. Choose another port.",
        ]]);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function update(Authenticatable $user, int $ruleId, array $params, ?HostingService $service = null): void
    {
        // The rule must be loaded first: a foreign (or unknown) rule id answers
        // 404 before anything is written, so a client can never retarget a rule
        // it does not own.
        $existing = $this->applicationForRule($user, $ruleId, $service);
        $this->assertPrivilege($user, $existing);

        // The Engine PUT cannot move a rule to another owner: it refuses an
        // `upstream_host` other than the rule's own username. Answer that 422
        // up front.
        $owner = trim(Payload::string($params['upstream_host'] ?? ''));
        if ($owner !== $existing->engine_username) {
            throw ValidationException::withMessages([
                'upstream_host' => [
                    "The upstream must be the project's own app, '{$existing->engine_username}': a project's rule cannot reach another project, the engine's services or the host.",
                ],
            ]);
        }

        $this->assertServerName($existing, $params['server_name'] ?? null);

        // The Engine's PUT does not accept `server_name`, and
        // `transport`/`listen_port` are fixed on update.
        unset($params['server_name'], $params['transport'], $params['listen_port'], $params['listen_ip'], $params['username']);

        $this->write(
            $existing,
            static fn (ProxyRulesApi $api) => $api->update($ruleId, $params),
            static fn (array $rules): bool => self::listsUpdated($rules, $ruleId, $params),
        );
    }

    /**
     * A client's rule is written into the shared webserver and bound on every
     * address of the host, so a low port could take one mail, DNS or another
     * server service needs. Below 1024 only the webserver's own 80 and 443 are
     * a client's, for an http rule; the Engine keeps its own reserved ports out
     * as well.
     *
     * @throws ValidationException keyed `listen_port`
     */
    private static function assertClientPort(string $transport, int $port): void
    {
        if ($port >= self::FIRST_CLIENT_PORT) {
            return;
        }
        if ($transport === 'http' && in_array($port, self::WEBSERVER_PORTS, true)) {
            return;
        }

        throw ValidationException::withMessages(['listen_port' => [self::PRIVILEGED_PORT]]);
    }

    /**
     * `server_name` must be exactly one of the project's own domains or
     * aliases, as the Engine requires, so it is refused here with the same
     * field. An IP is refused.
     */
    private function assertServerName(Application $application, mixed $serverName): void
    {
        if (! is_string($serverName) || trim($serverName) === '') {
            return;
        }

        if (filter_var($serverName, FILTER_VALIDATE_IP)) {
            throw ValidationException::withMessages(['server_name' => ['Select a domain; IP listen addresses are not allowed in Client Area.']]);
        }

        $name = strtolower(trim($serverName));
        $payload = Payload::object($application->engine_payload ?? null);
        $domains = array_merge(
            [Payload::string($application->domain)],
            Payload::strings($payload['domain_names'] ?? []),
        );

        foreach ($domains as $domain) {
            $domain = strtolower($domain);
            if ($domain !== '' && strcasecmp($name, $domain) === 0) {
                return;
            }
        }

        throw ValidationException::withMessages(['server_name' => ['The server name is not a domain of this project.']]);
    }

    public function delete(Authenticatable $user, int $ruleId, ?HostingService $service = null): void
    {
        $application = $this->applicationForRule($user, $ruleId, $service);
        $this->assertPrivilege($user, $application);

        $this->write(
            $application,
            static fn (ProxyRulesApi $api) => $api->delete($ruleId),
            static fn (array $rules): bool => self::listedRule($rules, $ruleId) === null,
        );
    }

    /**
     * Runs a rule create, update or delete. The Engine saves the rule, then
     * rebuilds and checks the webserver config, which can wait behind other
     * rebuilds, so the call may time out while the change still completes.
     * When the Engine took the call and answered too slowly, its rule list is
     * read again: a change it shows has succeeded, one it does not keeps the
     * timeout answer. The lookups stay under nginx's 60 s.
     *
     * @param  callable(ProxyRulesApi): mixed  $write
     * @param  callable(list<array<string, mixed>>): bool  $applied  the Engine's rule list shows the change
     */
    private function write(Application $application, callable $write, callable $applied): void
    {
        try {
            $write($this->api($application));

            return;
        } catch (EngineUnavailableException $e) {
            if (! $e->answeredTooSlowly()) {
                throw $e;
            }
            $slow = $e;
        }

        $lookup = new ProxyRulesApi($application->engine()->withTimeout(self::LOOKUP_TIMEOUT_SECONDS));
        $shown = EngineLookups::first(
            static fn (): ?bool => $applied($lookup->all()) ? true : null,
            self::LOOKUPS,
            self::LOOKUP_PAUSE_SECONDS,
        );
        if ($shown === null) {
            throw $slow;
        }
    }

    /**
     * Whether the list holds the rule a create sent: its project, transport
     * and listen port, and for an http rule its name.
     *
     * @param  list<array<string, mixed>>  $rules
     * @param  array<string, mixed>  $sent
     */
    private static function listsCreated(array $rules, array $sent): bool
    {
        $transport = Payload::string($sent['transport'] ?? '');
        foreach ($rules as $rule) {
            if (Payload::nullableString($rule['username'] ?? null) !== Payload::string($sent['username'] ?? '')
                || Payload::nullableString($rule['transport'] ?? null) !== $transport
                || Payload::int($rule['listen_port'] ?? null) !== Payload::int($sent['listen_port'] ?? null)) {
                continue;
            }
            if ($transport !== 'http' || strcasecmp(Payload::string($rule['server_name'] ?? ''), Payload::string($sent['server_name'] ?? '')) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the list shows the rule with every value an update sent.
     *
     * @param  list<array<string, mixed>>  $rules
     * @param  array<string, mixed>  $sent
     */
    private static function listsUpdated(array $rules, int $ruleId, array $sent): bool
    {
        $rule = self::listedRule($rules, $ruleId);
        if ($rule === null) {
            return false;
        }
        foreach ($sent as $field => $value) {
            if ($value === null || ! array_key_exists($field, $rule)) {
                continue;
            }
            $shown = $rule[$field];
            $same = is_bool($value) || is_bool($shown)
                ? filter_var($value, FILTER_VALIDATE_BOOLEAN) === filter_var($shown, FILTER_VALIDATE_BOOLEAN)
                : (string) (is_scalar($value) ? $value : '') === (string) (is_scalar($shown) ? $shown : '');
            if (! $same) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<array<string, mixed>>  $rules
     * @return array<string, mixed>|null
     */
    private static function listedRule(array $rules, int $ruleId): ?array
    {
        foreach ($rules as $rule) {
            if (Payload::int($rule['id'] ?? null) === $ruleId) {
                return $rule;
            }
        }

        return null;
    }

    /**
     * The application a proxy rule belongs to, so the
     * `hosting.manage_proxy_routing` privilege can be checked on it. Only the
     * Engine that served the rule may own it, matched by `(engine_id, engine_username)`.
     */
    private function applicationForUsername(Authenticatable $user, string $username, int $engineId, ?HostingService $service): Application
    {
        $application = collect($this->ownApplications($user, $service))
            ->first(fn (Application $app) => $app->engine_id === $engineId && $app->engine_username === $username);

        abort_if($application === null, 422, 'Unknown project.');

        return $application;
    }

    private function applicationForRule(Authenticatable $user, int $ruleId, ?HostingService $service): Application
    {
        $rule = $this->api()->show($ruleId);
        $username = $rule['username'] ?? null;

        abort_unless(is_string($username) && $username !== '', 404);

        $engineId = $this->defaultEngineId();
        $application = collect($this->ownApplications($user, $service))
            ->first(fn (Application $app) => $app->engine_id === $engineId && $app->engine_username === $username);

        abort_if($application === null, 404);

        return $application;
    }

    private function assertPrivilege(Authenticatable $user, Application $application): void
    {
        abort_unless(
            $this->access->allows($user, $application, 'hosting.manage_proxy_routing'),
            403,
            'You do not have permission to perform this action.',
        );
    }

    /**
     * @param  array<string, mixed>  $rule
     * @param  list<string>  $usernames
     */
    private function owned(array $rule, array $usernames): bool
    {
        $username = Payload::nullableString($rule['username'] ?? null);

        return $username !== null && in_array($username, $usernames, true);
    }

    /**
     * @return list<string>
     */
    private function usernames(Authenticatable $user, int $engineId, ?HostingService $service): array
    {
        /** @var list<string> $usernames */
        $usernames = collect($this->ownApplications($user, $service))
            ->filter(fn (Application $app) => $app->engine_id === $engineId)
            ->map(fn (Application $app) => $app->engine_username)
            ->values()
            ->all();

        return $usernames;
    }

    /**
     * The user's projects, or only those of the service the route names.
     *
     * @return list<Application>
     */
    private function ownApplications(Authenticatable $user, ?HostingService $service): array
    {
        $applications = array_values($this->applications->forUser($user)->all());

        return $service === null ? $applications : $this->services->applicationsOf($service, $applications);
    }

    /**
     * The Engine client for a proxy-rule call. When the rule's application is
     * known, use **its** Engine; the Engine-wide list uses the default one.
     */
    private function api(?Application $application = null): ProxyRulesApi
    {
        return new ProxyRulesApi(
            $application?->engine()
            ?? app(EngineResolver::class)->forEngine($this->defaultEngineId()),
        );
    }

    private function defaultEngineId(): int
    {
        return app(EngineResolver::class)->defaultEngineId();
    }
}
