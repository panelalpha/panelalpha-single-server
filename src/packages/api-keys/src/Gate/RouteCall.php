<?php

namespace PanelAlpha\ApiKeys\Gate;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Facade;
use stdClass;
use Symfony\Component\HttpFoundation\Response;

/**
 * One API route called in-process, as a signed-in user: a sub-request
 * through the HTTP kernel, so the route's own middleware, privilege checks,
 * validation and answer are exactly what a client gets. How an MCP tool runs
 * the REST operation it is: the tool was checked at the MCP server's door,
 * so the sub-request is marked ({@see ApiKeyGate::IN_PROCESS}) and the gate
 * lets it through.
 *
 * The sub-request carries no cookie, session or bearer: the guard is given the
 * user for the call only. Afterwards the guard and the container's `request`
 * are the outer request's again, whatever the route answered.
 */
final class RouteCall
{
    public function __construct(
        private readonly Application $app,
        private readonly Kernel $kernel,
        private readonly AuthFactory $auth,
    ) {}

    /**
     * @param  string  $path  the route's path, with the API's prefix (`/api/...`)
     * @param  array<array-key, mixed>  $query
     * @param  array<array-key, mixed>|null  $body  a JSON body (an object or a list), null for none; with files, the form's fields
     * @param  array<string, UploadedFile|list<UploadedFile>>  $files  files the route takes as a multipart upload
     * @param  string|null  $raw  bytes the route reads as its whole body (an archive), instead of JSON
     * @param  array<string, mixed>  $attributes  more request attributes for the sub-request
     */
    public function call(string $guard, Authenticatable $user, string $method, string $path, array $query, ?array $body, array $files = [], ?string $raw = null, array $attributes = []): Response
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
        $request->attributes->set(ApiKeyGate::IN_PROCESS, true);
        $request->attributes->add($attributes);

        $signedIn = $this->auth->guard($guard);
        // The outer request's user, when the same guard has one (an MCP server running its tools).
        $previous = method_exists($signedIn, 'hasUser') && $signedIn->hasUser() ? $signedIn->user() : null;
        if (method_exists($signedIn, 'setUser')) {
            $signedIn->setUser($user);
        }
        try {
            return $this->kernel->handle($request);
        } finally {
            if ($previous instanceof Authenticatable && method_exists($signedIn, 'setUser')) {
                $signedIn->setUser($previous);
            } elseif (method_exists($signedIn, 'forgetUser')) {
                $signedIn->forgetUser();
            }
            $this->app->instance('request', $outer);
            Facade::clearResolvedInstance('request');
        }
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
}
