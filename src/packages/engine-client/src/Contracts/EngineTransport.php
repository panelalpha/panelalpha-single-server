<?php

namespace PanelAlpha\EngineClient\Contracts;

use Illuminate\Http\Client\Response;

/**
 * Answers Engine API calls without HTTP, for a server that is not a
 * PanelAlpha Engine: a cPanel, DirectAdmin, Plesk or WP Cloud server that
 * edition-multi presents to the panel as an Engine with classic projects.
 *
 * An {@see \PanelAlpha\EngineClient\EngineConnection} with a transport sends
 * every call of its `EngineClient` here instead of over the network. The
 * client keeps its checks (path, write guard, call log, error mapping), so a
 * transport answers exactly what an Engine would: the status, the JSON body
 * (`data` envelope or bare, as on the Engine) and, for an area the server type
 * cannot serve, the Engine's 422 `{message}`.
 */
interface EngineTransport
{
    /**
     * @param  string  $method  GET, POST, PUT, DELETE
     * @param  string  $path  relative to the Engine API base, no leading slash (e.g. `projects/site1/domains`)
     * @param  array<string, mixed>  $options  the Guzzle options `EngineClient` would send: `query`, `json`,
     *                                         `multipart`, `headers`, `stream`
     */
    public function handle(string $method, string $path, array $options): Response;
}
