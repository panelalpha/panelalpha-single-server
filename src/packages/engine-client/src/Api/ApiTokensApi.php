<?php

namespace PanelAlpha\EngineClient\Api;

use Illuminate\Http\Client\Response;
use PanelAlpha\EngineClient\EngineClient;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Support\OptionalRoute;
use PanelAlpha\EngineClient\Support\Payload;
use stdClass;

/**
 * Engine REST API tokens (Engine 2.4.0): tokens for the REST API only, each
 * limited to some operations (`routes`, "VERB /path"; null for every one).
 * Whatever the panel mints stays within its own token.
 *
 * Thin and stateless; the Engine `data` is returned as arrays.
 *
 * Engine: `core/app/Http/Controllers/ApiTokenController.php` (`core/routes/api.php:131-136`).
 */
final class ApiTokensApi
{
    public function __construct(readonly EngineClient $engine) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function tokens(): array
    {
        return Payload::objects($this->engine->get('api-tokens')->json('data'));
    }

    /**
     * Mint a token. `expires_in` is a number and a unit (90d); null never
     * expires. `routes` null reaches every operation and `projects` null every
     * project; both keys are left out then.
     *
     * @param  list<string>|null  $routes
     * @param  list<string>|null  $projects
     * @return array<string, mixed> the token, `plain_text_token` included
     */
    public function createToken(string $name, ?string $expiresIn = null, ?array $routes = null, ?array $projects = null): array
    {
        $body = ['name' => $name];
        if ($expiresIn !== null) {
            $body['expires_in'] = $expiresIn;
        }
        if ($routes !== null) {
            $body['routes'] = $routes;
        }
        if ($projects !== null) {
            $body['projects'] = $projects;
        }

        return Payload::object($this->engine->post('api-tokens', $body)->json('data'));
    }

    /**
     * The operations a token can be limited to: `key`, `group`, `method`,
     * `path`, `access`, `deletes` and `project_scoped` each, and from a newer
     * Engine `summary` (the OpenAPI summary, null for none). Null on an Engine
     * that does not list them (404, or 405 where another verb owns the path).
     *
     * @return list<array<string, mixed>>|null
     */
    public function operations(): ?array
    {
        return OptionalRoute::call(fn (): array => Payload::objects($this->engine->get('api-tokens/operations')->json('data')));
    }

    /**
     * The Engine's OpenAPI 3 document (the one `l5-swagger:generate` writes),
     * decoded to objects so its empty objects stay objects. Null on an Engine
     * that does not serve it (404, or 405 where another verb owns the path); an
     * answer that is not a JSON object is refused as a 502.
     */
    public function openApi(): ?stdClass
    {
        $response = OptionalRoute::call(fn (): Response => $this->engine->get('api-tokens/openapi'));
        if ($response === null) {
            return null;
        }

        $document = json_decode($response->body());
        if (! $document instanceof stdClass) {
            throw new EngineRequestException(502, 'The Engine answered no OpenAPI document.', $response);
        }

        return $document;
    }

    /**
     * Replace a token's operation list; null lifts the limit, [] leaves it
     * able to call nothing.
     *
     * @param  list<string>|null  $routes
     * @return array<string, mixed>
     */
    public function setTokenRoutes(int $id, ?array $routes): array
    {
        return Payload::object($this->engine->put('api-tokens/'.$id.'/routes', ['routes' => $routes])->json('data'));
    }

    /**
     * @return array<string, mixed>
     */
    public function revokeToken(int $id): array
    {
        return Payload::object($this->engine->put('api-tokens/'.$id.'/revoke')->json('data'));
    }

    /**
     * @return array<string, mixed> the Engine's `{id}`
     */
    public function deleteToken(int $id): array
    {
        return Payload::object($this->engine->delete('api-tokens/'.$id)->json('data'));
    }
}
