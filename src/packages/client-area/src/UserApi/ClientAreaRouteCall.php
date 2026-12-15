<?php

namespace PanelAlpha\ClientArea\UserApi;

use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Facade;
use PanelAlpha\ClientArea\Contracts\PanelUser;
use PanelAlpha\ClientArea\Support\Payload;
use stdClass;
use Symfony\Component\HttpFoundation\Response;

/**
 * One Client Area route called from inside `<panel>/mcp`, as the user the MCP
 * key belongs to: a sub-request through the HTTP kernel, so the route's own
 * middleware (`auth`, the privilege checks, the activity log), validation and
 * answer are exactly the Client Area's. A tool can do no more than its user
 * can in the browser.
 *
 * The sub-request carries no cookie, no session and no bearer: the default
 * guard is given the user for the call only, so `auth` lets it through and the
 * privilege middleware reads that user, and the guard has no user again
 * afterwards. It is marked ({@see self::ATTRIBUTE}), asks for JSON from the
 * client's address on the client's host, and the container's `request` is the
 * MCP request again afterwards, whatever the route answered. Modelled on the
 * admin MCP server's own route call.
 */
final class ClientAreaRouteCall
{
    /** The request attribute that marks a call of `<panel>/mcp`. */
    public const string ATTRIBUTE = 'client-area.mcp-call';

    /** The request attribute holding the projects the MCP key is limited to. */
    public const string PROJECTS = 'client-area.mcp-call.projects';

    public function __construct(
        private readonly Application $app,
        private readonly Kernel $kernel,
        private readonly AuthFactory $auth,
    ) {}

    /**
     * @param  string  $path  the route's path, `/api/...`
     * @param  array<array-key, mixed>  $query
     * @param  array<array-key, mixed>|null  $body  a JSON body (an object or a list), null for none; with files, the form's fields
     * @param  array<string, UploadedFile|list<UploadedFile>>  $files  files the route takes as a multipart upload
     * @param  string|null  $raw  bytes the route reads as its whole body (an archive), instead of JSON
     * @param  list<string>|null  $projects  the usernames the MCP key is limited to, null for none ({@see projectsOf()})
     */
    public function call(PanelUser $user, string $method, string $path, array $query, ?array $body, array $files = [], ?string $raw = null, ?array $projects = null): Response
    {
        $outer = $this->app->make('request');
        if (! $outer instanceof Request) {
            $outer = Request::capture();
        }

        $server = [
            'HTTP_ACCEPT' => 'application/json',
            'REMOTE_ADDR' => $outer->ip() ?? '127.0.0.1',
        ];
        $content = null;
        $form = [];
        if ($raw !== null) {
            $server['CONTENT_TYPE'] = 'application/octet-stream';
            $content = $raw;
        } elseif ($files !== []) {
            $server['CONTENT_TYPE'] = 'multipart/form-data';
            $form = $body ?? [];
        } elseif ($body !== null) {
            $server['CONTENT_TYPE'] = 'application/json';
            $content = (string) json_encode($body === [] ? new stdClass : $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        $uri = $outer->getSchemeAndHttpHost().$path.($query === [] ? '' : '?'.http_build_query($query));
        $request = Request::create($uri, $method, $form, [], $files, $server, $content);
        $request->attributes->set(self::ATTRIBUTE, true);
        $request->attributes->set(self::PROJECTS, $projects);

        $guard = $this->auth->guard();
        $guard->setUser($user);
        try {
            return $this->kernel->handle($request);
        } finally {
            if (method_exists($guard, 'forgetUser')) {
                $guard->forgetUser();
            }
            $this->app->instance('request', $outer);
            Facade::clearResolvedInstance('request');
        }
    }

    /**
     * The projects the MCP key of this call is limited to, as a REST key's
     * are read from its abilities: null for a call that is no MCP call, or
     * whose key reaches every project.
     *
     * @return list<string>|null
     */
    public static function projectsOf(Request $request): ?array
    {
        return $request->attributes->has(self::PROJECTS) && is_array($request->attributes->get(self::PROJECTS))
            ? Payload::strings($request->attributes->get(self::PROJECTS))
            : null;
    }

    /**
     * A route's answer as a tool reads it: its decoded JSON, the text of an
     * answer that is not JSON, null for none (a 204, a file or a stream).
     */
    public static function data(Response $response): mixed
    {
        $content = $response->getContent();
        if ($content === false || $content === '') {
            return null;
        }

        return json_validate($content) ? json_decode($content, true) : $content;
    }

    /**
     * The route's own message for a refusal (`message`, else the first
     * validation error), else its status.
     */
    public static function message(int $status, mixed $data): string
    {
        $body = Payload::object($data);
        $message = Payload::nullableString($body['message'] ?? null);
        if ($message !== null && $message !== '') {
            return $message;
        }
        $errors = Payload::object($body['errors'] ?? null);
        foreach (array_keys($errors) as $field) {
            $first = Payload::strings($errors[$field])[0] ?? null;
            if ($first !== null) {
                return $first;
            }
        }

        return "HTTP {$status}";
    }
}
