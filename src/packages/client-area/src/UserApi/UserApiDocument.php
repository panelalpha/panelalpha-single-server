<?php

namespace PanelAlpha\ClientArea\UserApi;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\Route;
use PanelAlpha\ApiKeys\Gate\ApiKeyGate;
use PanelAlpha\ClientArea\Contracts\PanelUrl;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\Keys\ClientAreaApiRoutes;
use PanelAlpha\ClientArea\UserApi\Tools\McpTool;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCatalogue;
use PanelAlpha\ClientArea\UserApi\Tools\RouteTool;
use stdClass;

/**
 * The OpenAPI 3 document of the panel's REST API: the Client Area routes
 * offered to keys ({@see ClientAreaApiRoutes}) under `<panel>/api`, each
 * described by the tool that runs the same route when there is one (its
 * title, description and input schema), the panel as its server and a bearer
 * key required everywhere. For a caller it lists the operations their account
 * can use ({@see ClientAreaApiRoutes::all()}); exported for the website
 * (`api:openapi`), every operation the panel's plan offers.
 *
 * A path placeholder the route takes as a number is an `integer`, described
 * as the numeric id its list answers (`{domain}` of the e-mail routes is the
 * e-mail domain's id, not its name).
 */
final class UserApiDocument
{
    /** The shared answer of a call past the rate limit (`components/responses`). */
    private const string TOO_MANY = 'TooManyRequests';

    public const string TITLE = 'PanelAlpha API';

    public const string PATH = '/api';

    public const string VERSION = '1.0.0';

    /** The panel address an exported document names until the reader picks theirs. */
    public const string EXPORT_SERVER = 'https://panel.example.com';

    /**
     * The query parameters of a route no tool runs, which the tool's input
     * schema would otherwise give: the SSL eligibility check reads `?domain=`
     * (`DomainsController::sslEligibility`) and refuses a call without it.
     *
     * @var array<string, array<string, array{required: bool, schema: array<string, mixed>}>>
     */
    private const array ROUTE_QUERY = [
        'client-area.hosting.ssl.eligibility' => [
            'domain' => ['required' => true, 'schema' => ['type' => 'string', 'maxLength' => 255, 'description' => 'The domain, as domain_list answers it.']],
        ],
    ];

    public function __construct(
        private readonly PanelUrl $panelUrl,
        private readonly ClientAreaApiRoutes $routes,
        private readonly McpToolCatalogue $tools,
    ) {}

    /**
     * The document as JSON.
     */
    public function json(?Authenticatable $caller = null): string
    {
        $server = (object) ['url' => rtrim($this->panelUrl->base(), '/').self::PATH];

        return (string) json_encode($this->document($server, $this->routes->all($caller)), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * The document of every operation a panel on `$plan` offers to keys
     * ({@see ClientAreaApiRoutes::onPlan()}), for publishing: no caller, the
     * panel's address a server variable ({@see EXPORT_SERVER}), and the same
     * bytes for the same code.
     */
    public function export(string $plan): string
    {
        $server = (object) [
            'url' => '{panel}'.self::PATH,
            'variables' => (object) ['panel' => (object) [
                'default' => self::EXPORT_SERVER,
                'description' => 'Your panel\'s address, as you open its Client Area.',
            ]],
        ];

        return json_encode($this->document($server, $this->routes->onPlan($plan)), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
    }

    /**
     * @param  array<string, Route>  $operations  operation => route
     */
    private function document(object $server, array $operations): stdClass
    {
        /** @var array<string, stdClass> $paths */
        $paths = [];
        foreach ($operations as $operation => $route) {
            $parts = explode(' ', $operation, 2);
            $method = $parts[0];
            $path = $parts[1] ?? '';
            $item = $paths[$path] ?? new stdClass;
            $item->{strtolower($method)} = $this->operation($route, $method, $path);
            $paths[$path] = $item;
        }
        ksort($paths, SORT_STRING);

        $document = new stdClass;
        $document->openapi = '3.0.3';
        $document->info = (object) [
            'title' => self::TITLE,
            'version' => self::VERSION,
            'description' => 'Every key reads this document at `GET /user-api/openapi.json` and the operation list at `GET /user-api/catalogue`, whatever it is limited to. The answers are the Client Area\'s own: no response schemas are published. '
                .'A key limited to some projects, as an MCP key can be, reaches only those: an operation on another project answers 403 "This key may not reach that project.", '
                .'an operation on no project 403 as well, except `GET /projects`, which lists only those projects. A key without a project limit reaches every project of its user.',
        ];
        $document->servers = [$server];
        $document->security = [(object) ['bearerAuth' => []]];
        $document->paths = (object) $paths;
        $document->components = (object) [
            'securitySchemes' => (object) ['bearerAuth' => (object) [
                'type' => 'http',
                'scheme' => 'bearer',
                'description' => 'A REST key made under My Account → API, sent as `Authorization: Bearer <key>`.',
            ]],
            'headers' => self::rateLimitHeaders(),
            'responses' => (object) [self::TOO_MANY => self::tooManyResponse()],
        ];

        return $document;
    }

    /**
     * One route as an OpenAPI operation: its path placeholders, and, when a
     * tool runs the route, the tool's other arguments ({@see toolInput()}).
     */
    private function operation(Route $route, string $method, string $path): stdClass
    {
        preg_match_all('#\{([^}]+)\}#', $path, $names);
        $placeholders = $names[1];

        $tool = $this->tools->toolOfRoute((string) $route->getName());
        $definition = $tool === null ? [] : $tool::definition();
        $schema = Payload::object($definition['inputSchema'] ?? null);
        $properties = self::properties($schema['properties'] ?? null);

        $operation = new stdClass;
        $operation->operationId = $tool === null ? (string) ($route->getName() ?? strtolower($method).str_replace(['/', '{', '}'], ['_', '', ''], $path)) : Payload::string($tool::NAME);
        $operation->summary = Payload::string($definition['title'] ?? self::routeSummary($route->getName(), $method, $path));
        if (isset($definition['description'])) {
            $operation->description = Payload::string($definition['description']);
        }
        $operation->tags = [Payload::string($tool === null ? 'other' : $tool::TOOLSET)];

        [$toolParameters, $body] = $tool === null ? [self::routeQuery($route), null] : self::toolInput($tool, $method, $placeholders, $properties, Payload::strings($schema['required'] ?? []));
        if ($body !== null) {
            $operation->requestBody = $body;
        }
        $parameters = [...self::pathParameters($route, $placeholders, $properties), ...$toolParameters];
        if ($parameters !== []) {
            $operation->parameters = $parameters;
        }
        $operation->responses = self::responses();

        return $operation;
    }

    /**
     * A readable title for a route no tool runs, from its name: the words of
     * the name without the `client-area` / `user` prefix, led by the verb its
     * last word or its HTTP method stands for (`tasks.index` is "List tasks",
     * `user.billing.invoice.download` is "Download billing invoice").
     */
    private static function routeSummary(?string $name, string $method, string $path): string
    {
        if ($name === null || $name === '') {
            return $method.' '.$path;
        }

        $words = preg_split('/[.\-_]+/', $name) ?: [];
        while ($words !== [] && in_array($words[0], ['client-area', 'client', 'area', 'user', 'api'], true)) {
            array_shift($words);
        }
        $words = array_map(static fn (string $word): string => $word === 'instances' ? 'projects' : ($word === 'instance' ? 'project' : $word), $words);

        $verbs = [
            'index' => 'List', 'show' => 'Show', 'store' => 'Create', 'create' => 'Create', 'update' => 'Update',
            'destroy' => 'Delete', 'delete' => 'Delete', 'download' => 'Download', 'upload' => 'Upload',
        ];
        $last = end($words);
        if ($last !== false && isset($verbs[$last])) {
            array_pop($words);
            $verb = $verbs[$last];
        } else {
            $verb = match (strtoupper($method)) {
                'POST' => 'Create',
                'PUT', 'PATCH' => 'Update',
                'DELETE' => 'Delete',
                default => 'Show',
            };
        }

        return trim($verb.' '.implode(' ', $words));
    }

    /**
     * The query parameters a route no tool runs reads ({@see self::ROUTE_QUERY}).
     *
     * @return list<object>
     */
    private static function routeQuery(Route $route): array
    {
        $parameters = [];
        foreach (self::ROUTE_QUERY[(string) $route->getName()] ?? [] as $name => $parameter) {
            $parameters[] = (object) ['name' => $name, 'in' => 'query', 'required' => $parameter['required'], 'schema' => (object) $parameter['schema']];
        }

        return $parameters;
    }

    /**
     * The route's path placeholders as parameters.
     *
     * @param  list<string>  $placeholders
     * @param  array<string, array<string, mixed>>  $properties  the tool's input properties
     * @return list<object>
     */
    private static function pathParameters(Route $route, array $placeholders, array $properties): array
    {
        $parameters = [];
        foreach ($placeholders as $placeholder) {
            $parameter = (object) [
                'name' => $placeholder,
                'in' => 'path',
                'required' => true,
                'schema' => self::placeholderSchema($route, $placeholder, $properties),
            ];
            if (! in_array($placeholder, ClientAreaApiRoutes::PROJECT_PARAMETERS, true) && self::numeric($route, $placeholder)) {
                $parameter->description = "The numeric id of the {$placeholder}, as its list answers it (`id`), not its name.";
            }
            $parameters[] = $parameter;
        }

        return $parameters;
    }

    /**
     * The tool's arguments the path does not take, under the route's field
     * names: the acknowledgements the route requires (which the tool sends
     * itself) as query parameters, then the rest in the query string of a GET
     * or the request body of any other method.
     *
     * @param  class-string<McpTool>  $tool
     * @param  list<string>  $placeholders
     * @param  array<string, array<string, mixed>>  $properties  the tool's input properties
     * @param  list<string>  $required  the tool's required arguments
     * @return array{list<object>, object|null} the query parameters and the request body
     */
    private static function toolInput(string $tool, string $method, array $placeholders, array $properties, array $required): array
    {
        // A tool on its own route takes its arguments under their own names.
        $routed = is_subclass_of($tool, RouteTool::class) ? $tool : null;
        /** @var array<string, string> $fields */
        $fields = $routed === null ? [] : $routed::FIELDS;
        /** @var array<string, string> $byParameter */
        $byParameter = $routed === null ? [] : $routed::PARAMETERS;
        // Only a project tool's `name` is the project in the path; a server tool's is a field of its own.
        $projectName = $tool::SCOPE === McpTool::PROJECT ? ['name'] : [];
        $taken = [...array_values($byParameter), ...$placeholders, ...$projectName];
        $rest = [];
        foreach ($properties as $argument => $property) {
            if (in_array($argument, $taken, true)) {
                continue;
            }
            $field = array_search($argument, $fields, true);
            $rest[is_string($field) ? $field : $argument] = $property;
        }
        $requiredFields = array_values(array_filter(array_keys($rest), static fn (string $field): bool => in_array($fields[$field] ?? $field, $required, true)));

        $parameters = [];
        foreach ($routed === null ? [] : $routed::ACKNOWLEDGEMENTS as $acknowledgement) {
            $parameters[] = (object) [
                'name' => $acknowledgement,
                'in' => 'query',
                'required' => true,
                'description' => 'Must be `1` (or `true`): the acknowledgement the Client Area\'s confirmation dialog gives; without it the call is refused with 422.',
                'schema' => (object) ['type' => 'boolean', 'enum' => [true]],
            ];
        }
        // Optional fields the route reads that no argument fills (the file manager's `disk`).
        $rest += $routed === null ? [] : $routed::routeOnlyFields();
        // Fields the route reads from the query whatever the method are documented as query parameters, not body fields.
        if ($routed !== null && $method !== 'GET') {
            foreach ($routed::QUERY as $field) {
                if (array_key_exists($field, $rest)) {
                    $parameters[] = (object) ['name' => $field, 'in' => 'query', 'required' => in_array($field, $requiredFields, true), 'schema' => (object) Payload::object($rest[$field])];
                    unset($rest[$field]);
                }
            }
            $requiredFields = array_values(array_diff($requiredFields, $routed::QUERY));
        }

        // A route whose body the tool reshapes documents its own.
        $body = $routed === null ? null : $routed::routeBody();
        if ($body !== null && $method !== 'GET') {
            return [$parameters, self::requestBody($body['content'], $body['properties'], $body['required'])];
        }
        // A route whose body is not an object (a bare list) documents its schema whole.
        $schema = $routed === null ? null : $routed::routeBodySchema();
        if ($schema !== null && $method !== 'GET') {
            return [$parameters, (object) ['required' => true, 'content' => (object) ['application/json' => (object) ['schema' => self::schemaObject($schema)]]]];
        }
        if ($method === 'GET') {
            foreach ($rest as $field => $property) {
                $parameters[] = (object) ['name' => $field, 'in' => 'query', 'required' => in_array($field, $requiredFields, true), 'schema' => self::schemaObject($property)];
            }

            return [$parameters, null];
        }

        return [$parameters, $rest === [] ? null : self::requestBody('application/json', $rest, $requiredFields)];
    }

    /**
     * An object request body of this content type.
     *
     * @param  array<array-key, mixed>  $properties
     * @param  list<string>  $required
     */
    private static function requestBody(string $content, array $properties, array $required): object
    {
        return (object) [
            'required' => $required !== [],
            'content' => (object) [$content => (object) ['schema' => self::schemaObject(['type' => 'object', 'properties' => $properties, 'required' => $required])]],
        ];
    }

    /**
     * A tool's JSON Schema as an OpenAPI 3.0 schema: a list of types is one
     * type with `nullable`, or `anyOf` the types; an empty `required` is left
     * out (3.0 takes none), and `properties` stays an object when empty.
     *
     * @return array<string, mixed>
     */
    private static function schema(mixed $schema): array
    {
        $schema = Payload::object($schema instanceof stdClass ? get_object_vars($schema) : $schema);
        $types = Payload::strings($schema['type'] ?? null);
        if ($types !== []) {
            unset($schema['type']);
            $named = array_values(array_filter($types, static fn (string $type): bool => $type !== 'null'));
            if (count($named) === 1) {
                $schema['type'] = $named[0];
            } elseif ($named !== []) {
                $schema['anyOf'] = array_map(static fn (string $type): array => ['type' => $type], $named);
            }
            if (in_array('null', $types, true)) {
                $schema['nullable'] = true;
            }
        }
        if (($schema['required'] ?? null) === []) {
            unset($schema['required']);
        }
        if (array_key_exists('properties', $schema)) {
            $schema['properties'] = (object) array_map(self::schemaObject(...), self::properties($schema['properties']));
        }
        foreach (['items', 'additionalProperties'] as $keyword) {
            if (is_array($schema[$keyword] ?? null) || ($schema[$keyword] ?? null) instanceof stdClass) {
                $schema[$keyword] = self::schemaObject($schema[$keyword]);
            }
        }
        foreach (['anyOf', 'oneOf', 'allOf'] as $keyword) {
            if (is_array($schema[$keyword] ?? null)) {
                $schema[$keyword] = array_map(self::schemaObject(...), array_values(Payload::object($schema[$keyword])));
            }
        }

        return $schema;
    }

    /**
     * {@see schema()} as an object, so an empty schema stays `{}`.
     */
    private static function schemaObject(mixed $schema): object
    {
        return (object) self::schema($schema);
    }

    /**
     * What every operation answers: the Client Area's answer with the rate
     * limit headers, the rate limit's 429, a refusal.
     */
    private static function responses(): object
    {
        return (object) [
            '200' => (object) [
                'description' => 'The Client Area\'s answer, as its own pages read it.',
                'headers' => (object) [
                    'X-RateLimit-Limit' => (object) ['$ref' => '#/components/headers/X-RateLimit-Limit'],
                    'X-RateLimit-Remaining' => (object) ['$ref' => '#/components/headers/X-RateLimit-Remaining'],
                ],
            ],
            '429' => (object) ['$ref' => '#/components/responses/'.self::TOO_MANY],
            '4XX' => (object) ['description' => 'Refused, with the reason as `message` (and `errors` for a validation error).'],
        ];
    }

    /**
     * Whether the route takes the placeholder as a number only (`whereNumber`).
     */
    private static function numeric(Route $route, string $placeholder): bool
    {
        return in_array($route->wheres[$placeholder] ?? null, ['[0-9]+', '\\d+'], true);
    }

    /**
     * A path placeholder's schema: an id is an integer – every project, a
     * `whereNumber` constraint, a tool input typed `integer`, or a controller
     * argument the route takes as a number – a `whereIn` its
     * values, any other constraint a pattern; unconstrained, any string.
     *
     * @param  array<string, array<string, mixed>>  $properties  the tool's input properties
     */
    private static function placeholderSchema(Route $route, string $placeholder, array $properties): stdClass
    {
        $constraint = $route->wheres[$placeholder] ?? null;
        if (in_array($placeholder, ClientAreaApiRoutes::PROJECT_PARAMETERS, true)
            || self::numeric($route, $placeholder)
            || ($properties[$placeholder]['type'] ?? null) === 'integer'
            || self::numericArgument($route, $placeholder)) {
            return (object) ['type' => 'integer'];
        }
        if (! is_string($constraint) || $constraint === '') {
            return (object) ['type' => 'string'];
        }
        // `whereIn` joins its values with `|` as they are.
        if (preg_match('/^[A-Za-z0-9_-]+(?:\|[A-Za-z0-9_-]+)+$/', $constraint) === 1) {
            return (object) ['type' => 'string', 'enum' => explode('|', $constraint)];
        }

        return (object) ['type' => 'string', 'pattern' => '^(?:'.$constraint.')$'];
    }

    /**
     * Whether the controller takes the placeholder as a number: an `int`
     * argument, or a model bound by its incrementing integer key (not by
     * another field, `{record:hash}`, or a model's own route key).
     */
    private static function numericArgument(Route $route, string $placeholder): bool
    {
        if ($route->bindingFieldFor($placeholder) !== null) {
            return false;
        }
        try {
            $arguments = $route->signatureParameters();
        } catch (\Throwable) {
            return false;
        }
        foreach ($arguments as $argument) {
            if ($argument->getName() !== $placeholder) {
                continue;
            }
            $type = $argument->getType();
            if (! $type instanceof \ReflectionNamedType) {
                return false;
            }
            if ($type->getName() === 'int') {
                return true;
            }
            $class = $type->getName();
            if (! is_subclass_of($class, Model::class)) {
                return false;
            }
            $model = new $class;

            return $model->getIncrementing() && $model->getKeyType() === 'int' && $model->getRouteKeyName() === $model->getKeyName();
        }

        return false;
    }

    /**
     * The key's rate limit (`ApiKeyGate`): the limit and what is left of it on
     * every answered call, and how long to wait on a refused one.
     */
    private static function rateLimitHeaders(): stdClass
    {
        return (object) [
            'X-RateLimit-Limit' => (object) [
                'description' => sprintf('Calls a minute this key may make (%d per key; %d per address, whichever keys it uses).', ApiKeyGate::PER_KEY_PER_MINUTE, ApiKeyGate::PER_IP_PER_MINUTE),
                'schema' => (object) ['type' => 'integer'],
            ],
            'X-RateLimit-Remaining' => (object) [
                'description' => 'Calls left in the current minute.',
                'schema' => (object) ['type' => 'integer'],
            ],
            'Retry-After' => (object) [
                'description' => 'Seconds to wait before the next call.',
                'schema' => (object) ['type' => 'integer'],
            ],
        ];
    }

    private static function tooManyResponse(): stdClass
    {
        return (object) [
            'description' => 'Past the key\'s or the address\'s rate limit: wait `Retry-After` seconds. The body\'s `message` is "'.ApiKeyGate::TOO_MANY.'"',
            'headers' => (object) [
                'Retry-After' => (object) ['$ref' => '#/components/headers/Retry-After'],
                'X-RateLimit-Limit' => (object) ['$ref' => '#/components/headers/X-RateLimit-Limit'],
                'X-RateLimit-Remaining' => (object) ['$ref' => '#/components/headers/X-RateLimit-Remaining'],
            ],
        ];
    }

    /**
     * An input schema's `properties`, an object when empty.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function properties(mixed $properties): array
    {
        return array_map(static fn (mixed $property): array => Payload::object($property instanceof stdClass ? get_object_vars($property) : $property), Payload::object($properties instanceof stdClass ? get_object_vars($properties) : $properties));
    }
}
