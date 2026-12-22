<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Str;
use PanelAlpha\ClientArea\Contracts\ServiceDirectory;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\ClientAreaRouteCall;
use PanelAlpha\EngineClient\EnginePath;
use PanelAlpha\ClientArea\UserApi\NativeAnswer;
use PanelAlpha\ClientArea\UserApi\UserApiRefusal;

/**
 * A tool that is one Client Area route ({@see ROUTE}), run as the token's user
 * ({@see ClientAreaRouteCall}): the route's own privilege checks, validation
 * and answer, exactly as in the browser, on top of the gate's.
 *
 * The route's parameters come from the call: {@see PROJECT_PARAMETER} from the
 * project the router resolved from `name`, any other from the argument of the
 * same name, or of the name {@see PARAMETERS} gives. Every other argument the
 * tool's input schema declares is a field of the query string of a GET and of
 * the JSON body otherwise ({@see QUERY} names those always in the query), under
 * its own name or the one {@see FIELDS} gives; an argument the schema does not
 * declare is never passed on. A 4xx or 5xx answer is a refusal with the
 * route's own message.
 *
 * `name` is the project on a project tool ({@see McpTool::PROJECT}), so a
 * route parameter or field called `name` (a database's, a user's) takes
 * another argument through those maps there; an account tool has no project,
 * so its `name` is a field like any other (`wp_install`'s site title).
 *
 * The project also fills the route parameters {@see FROM_PROJECT} names, and
 * {@see DEFAULTS} the ones of a fixed value.
 *
 * A tool whose route takes another body builds it in {@see input()}, files
 * for a multipart upload in {@see uploads()}, a raw body in {@see raw()}, and turns an answer that is a
 * failure in a 2xx body, or a shape a client reads badly, in {@see output()}.
 */
abstract class RouteTool extends McpTool
{
    /**
     * The Client Area route's name.
     *
     * @var string
     */
    public const string ROUTE = '';

    /** The route parameter the project fills, with its panel id. */
    public const string PROJECT_PARAMETER = 'application';

    /**
     * Route parameters the project fills besides {@see PROJECT_PARAMETER}:
     * parameter => `id` (the project's) or `service` (the id of the service
     * it is on, {@see ServiceDirectory::ofApplication()}).
     *
     * @var array<string, string>
     */
    public const array FROM_PROJECT = [];

    /**
     * Route parameters of a fixed value: parameter => value.
     *
     * @var array<string, string>
     */
    public const array DEFAULTS = [];

    /**
     * Route parameters filled from an argument of another name.
     *
     * @var array<string, string> parameter => argument
     */
    public const array PARAMETERS = [];

    /**
     * Route parameters whose value may span path segments (a nested theme's
     * `<folder>/<folder>`): each segment is still checked, and the route's own
     * constraint decides the form.
     *
     * @var list<string>
     */
    public const array MULTI_SEGMENT = [];

    /**
     * Query or body fields filled from an argument of another name.
     *
     * @var array<string, string> field => argument
     */
    public const array FIELDS = [];

    /**
     * Fields sent in the query string whatever the method: what the route
     * reads from the query on a DELETE or a PUT.
     *
     * @var list<string>
     */
    public const array QUERY = [];

    /**
     * Fields a destructive route requires to be accepted (`1`/`true`), as the
     * Client Area's confirmation dialog sends them: the call itself is the
     * confirmation, so the tool sends them ({@see input()}), and the REST
     * reference documents them for a direct caller.
     *
     * @var list<string>
     */
    public const array ACKNOWLEDGEMENTS = [];

    /** The route constraint of a parameter that takes the rest of the path. */
    private const string REST_OF_PATH = '.+';

    public function __construct(
        private readonly ClientAreaRouteCall $routes,
        private readonly Router $router,
        private readonly UrlGenerator $urls,
        private readonly ServiceDirectory $services,
    ) {}

    protected function call(McpToolCall $call): NativeAnswer
    {
        $route = $this->route();
        [$parameters, $used] = $this->parameters($route, $call);
        $fields = self::fields($call->arguments, $used);

        $method = static::METHOD;
        $raw = $method === 'GET' ? null : static::raw($fields);
        $query = $method === 'GET' ? static::input($fields) : ($raw === null ? array_intersect_key($fields, array_flip(static::QUERY)) : static::input($fields));
        $body = $method === 'GET' || $raw !== null ? null : static::input(array_diff_key($fields, $query));
        $uploads = $body === null ? [] : static::uploads($fields);
        try {
            $response = $this->routes->call(
                $call->user,
                $method,
                $this->urls->route(static::ROUTE, $parameters, false),
                $query,
                $body,
                $uploads,
                $raw,
                $call->token?->projects,
            );
        } finally {
            self::remove($uploads);
        }

        $status = $response->getStatusCode();
        if ($status >= 400) {
            $data = ClientAreaRouteCall::data($response);

            throw new UserApiRefusal($status, static::inArgumentNames($data, ClientAreaRouteCall::message($status, $data)));
        }

        return new NativeAnswer(
            static::output(self::body(ClientAreaRouteCall::data($response))),
            $status,
            $call->project === null ? 0 : $call->project->engine_id,
            $call->project === null ? null : (string) $call->project->engine_username,
        );
    }

    /** The route parameters (each one path segment) before the confirm gate answers. */
    protected function preflight(McpToolCall $call): void
    {
        $this->parameters($this->route(), $call);
    }

    private function route(): Route
    {
        $route = $this->router->getRoutes()->getByName(static::ROUTE);
        if (! $route instanceof Route) {
            throw new \LogicException(static::NAME.' names no registered route: '.static::ROUTE.'.');
        }

        return $route;
    }

    /**
     * The route's parameters from the call, and the arguments they took
     * (`name` on a project tool: it is the project).
     *
     * @return array{array<string, string>, list<string>}
     *
     * @throws UserApiRefusal
     */
    private function parameters(Route $route, McpToolCall $call): array
    {
        $parameters = [];
        $used = static::SCOPE === self::PROJECT ? ['name'] : [];
        foreach (Payload::strings($route->parameterNames()) as $parameter) {
            if ($parameter === static::PROJECT_PARAMETER && $call->project !== null) {
                $parameters[$parameter] = (string) Payload::int($call->project->getKey());

                continue;
            }
            if (isset(static::FROM_PROJECT[$parameter]) && $call->project !== null) {
                $parameters[$parameter] = (string) (static::FROM_PROJECT[$parameter] === 'service'
                    ? $this->services->ofApplication($call->project)->id
                    : Payload::int($call->project->getKey()));

                continue;
            }
            if (isset(static::DEFAULTS[$parameter])) {
                $parameters[$parameter] = static::DEFAULTS[$parameter];

                continue;
            }
            $argument = static::PARAMETERS[$parameter] ?? $parameter;
            $parameters[$parameter] = self::pathValue($route, $parameter, $argument, $call->arguments[$argument] ?? null);
            $used[] = $argument;
        }

        return [$parameters, $used];
    }

    private static function isPathValue(string $value, bool $multiSegment): bool
    {
        foreach ($multiSegment ? explode('/', $value) : [$value] as $segment) {
            if (! EnginePath::isName($segment)) {
                return false;
            }
        }

        return true;
    }

    /**
     * A route parameter's value from its argument.
     *
     * @throws UserApiRefusal when it is missing, would leave the tool's route or breaks the route's constraint
     */
    private static function pathValue(Route $route, string $parameter, string $argument, mixed $value): string
    {
        if (! is_string($value) && ! is_int($value)) {
            throw new UserApiRefusal(422, "Pass `{$argument}` to call ".static::NAME.'.');
        }
        $value = (string) $value;
        $constraint = Payload::nullableString($route->wheres[$parameter] ?? null);
        // A search term keeps its `/`; the URL generator encodes the rest.
        if ($constraint === self::REST_OF_PATH && $value !== '') {
            return $value;
        }
        // One path segment of the tool's own route: never one that lands
        // the call on another route.
        if (! self::isPathValue($value, in_array($parameter, static::MULTI_SEGMENT, true))) {
            throw new UserApiRefusal(422, "`{$argument}` may not be `.` or `..`, or contain `/`, `\\` or a control character.");
        }
        // A value the route's own constraint refuses (`whereNumber`) would match no route.
        if ($constraint !== null && preg_match('#^(?:'.$constraint.')$#Du', $value) !== 1) {
            throw new UserApiRefusal(422, $constraint === '[0-9]+'
                ? "`{$argument}` must be a whole number of 0 or more."
                : "`{$argument}` is not in the form ".static::NAME.' takes.');
        }

        return $value;
    }

    /**
     * The arguments the input schema declares and no route parameter took,
     * under their field names ({@see FIELDS}).
     *
     * @param  array<string, mixed>  $arguments
     * @param  list<string>  $used
     * @return array<array-key, mixed>
     */
    private static function fields(array $arguments, array $used): array
    {
        $declared = array_keys(Payload::object(Payload::object(static::definition()['inputSchema'] ?? null)['properties'] ?? null));
        $passed = array_intersect_key($arguments, array_flip(array_diff($declared, $used)));
        $fieldOf = array_flip(static::FIELDS);

        return array_combine(array_map(static fn (string $argument): string => $fieldOf[$argument] ?? $argument, array_keys($passed)), $passed);
    }

    /**
     * The route's refusal in the tool's words: a field error of a route field
     * that an argument of another name fills ({@see FIELDS}) names that
     * argument, as the call sent it.
     */
    public static function inArgumentNames(mixed $data, string $message): string
    {
        $errors = Payload::object(Payload::object($data)['errors'] ?? null);
        foreach (static::FIELDS as $field => $argument) {
            if (! array_key_exists($field, $errors)) {
                continue;
            }
            // Laravel's `:attribute` of the field: snake case, spaces for underscores.
            $shown = str_replace('_', ' ', Str::snake($field));
            $message = preg_replace('/\b(The|selected) '.preg_quote($shown, '/').'\b/', '$1 '.$argument, $message) ?? $message;
        }

        return $message;
    }

    /**
     * Remove the temporary files of an upload once the route answered.
     *
     * @param  array<string, UploadedFile|list<UploadedFile>>  $uploads
     */
    private static function remove(array $uploads): void
    {
        foreach ($uploads as $upload) {
            foreach (is_array($upload) ? $upload : [$upload] as $file) {
                @unlink($file->getPathname());
            }
        }
    }

    /**
     * The JSON body the route takes, or the query string of a GET, from the
     * fields the call passes: a tool whose route takes another shape (a bare
     * list, a confirmation the call itself is, a page size) builds it here.
     *
     * @param  array<array-key, mixed>  $fields
     * @return array<array-key, mixed>
     */
    protected static function input(array $fields): array
    {
        return $fields;
    }

    /**
     * The route's own body for the REST reference, where {@see input()}
     * reshapes the tool's arguments: `content` (`application/json` or
     * `multipart/form-data`), `properties` and `required`; null when the
     * route takes the tool's arguments as they are.
     *
     * @return array{content: string, properties: array<string, array<string, mixed>>, required: list<string>}|null
     */
    public static function routeBody(): ?array
    {
        return null;
    }

    /**
     * The route's whole body schema for the REST reference where that body is
     * not an object (a bare list of rows, which {@see routeBody()} cannot
     * describe); null otherwise.
     *
     * @return array<string, mixed>|null
     */
    public static function routeBodySchema(): ?array
    {
        return null;
    }

    /**
     * Optional fields the route reads that no tool argument fills, for the
     * REST reference.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function routeOnlyFields(): array
    {
        return [];
    }

    /**
     * Files the route takes as a multipart upload, built from the call's
     * fields ({@see upload()}); the body is then the form's fields. They are
     * removed once the route answered.
     *
     * @param  array<array-key, mixed>  $fields
     * @return array<string, UploadedFile|list<UploadedFile>>
     *
     * @throws UserApiRefusal when a file the call passes cannot be read
     */
    protected static function uploads(array $fields): array
    {
        return [];
    }

    /**
     * The whole body of a route that reads its request body as the upload
     * itself (an archive); the fields ({@see input()}) are then its query
     * string. Null for a route that takes JSON.
     *
     * @param  array<array-key, mixed>  $fields
     *
     * @throws UserApiRefusal when the bytes the call passes cannot be read
     */
    protected static function raw(array $fields): ?string
    {
        return null;
    }

    /**
     * The tool's data from the route's answer: a tool whose route answers a
     * failure in a 2xx body, or in a shape a client reads badly, turns it here.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     *
     * @throws UserApiRefusal
     */
    protected static function output(array $data): array
    {
        return $data;
    }

    /**
     * A file of these bytes, for {@see uploads()}.
     */
    protected static function upload(string $name, string $bytes): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'pa-mcp-');
        if ($path === false || file_put_contents($path, $bytes) === false) {
            throw new \RuntimeException('The upload could not be written.');
        }

        return new UploadedFile($path, $name, null, null, true);
    }

    /**
     * The route's JSON answer as the tool's data; any other answer under
     * `value`.
     *
     * @return array<array-key, mixed>
     */
    private static function body(mixed $data): array
    {
        return is_array($data) ? $data : ['value' => $data];
    }
}
