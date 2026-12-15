<?php

namespace PanelAlpha\EngineClient\Api;

use PanelAlpha\EngineClient\EngineClient;
use PanelAlpha\EngineClient\Support\Payload;

/**
 * The Engine's secret vault (Engine 2.3.0; only on an Engine that
 * lists `project_source`). A vault entry is used by its `ref`
 * (`vault:<random key>`) exactly as the Engine answers it, never built from
 * its `id`. No call here sends or receives a secret: the customer pastes it
 * into the Engine's own form (`url`), and the Engine never answers it back.
 *
 * Engine: core/app/Http/Controllers/SecretVaultController.php.
 */
final class VaultApi
{
    public function __construct(readonly EngineClient $engine) {}

    /**
     * Generate an SSH deploy key before any project exists (`POST
     * /vault/deploy-keys`, 201). The answer carries `ref`, `public_key`,
     * `fingerprint` and `hosts[]` (`{host, pinned, fingerprints}`), never the
     * private half. The customer adds `public_key` to the repository; the key
     * then goes as `source.auth: {type: deploy_key, key: <ref>}` with an SSH
     * URL. A `project`-scope key is claimed by the first project that uses it.
     * 422 `host_invalid` / `host_unreachable` on `host`.
     *
     * Engine: core/routes/api.php:131 -> SecretVaultController::storeDeployKey
     * (`VaultDeployKeyStoreRequest`).
     *
     * @param  array{scope?: 'project'|'global', project?: string, purpose?: string, host?: string, expires_in?: int}  $params
     *         `host` only for a git server other than github.com, gitlab.com and bitbucket.org
     * @return array<string, mixed>
     */
    public function createDeployKey(array $params = []): array
    {
        return Payload::object($this->engine->post('vault/deploy-keys', array_filter(
            $params,
            static fn (mixed $value): bool => $value !== null && $value !== '',
        ))->json('data'));
    }

    /**
     * Mint a paste slot (`POST /vault/secrets`, 201): the entry with `ref`,
     * `url` (the Engine's paste form) and `url_expires_in` (seconds the form
     * stays open, 3600 on Engine 2.3.0). 422 on an unknown `type`, `scope`,
     * `project` or `verify_with`.
     *
     * Engine: core/routes/api.php:168 -> SecretVaultController::store.
     *
     * @param  array{type: string, scope?: 'project'|'global', project?: string|null, purpose?: string|null, expires_in?: int|null, verify_with?: array<string, string>|null}  $params
     *         a null or empty value is left out
     * @return array<string, mixed>
     */
    public function createSecret(array $params): array
    {
        return Payload::object($this->engine->post('vault/secrets', array_filter(
            $params,
            static fn (mixed $value): bool => $value !== null && $value !== '',
        ))->json('data'));
    }

    /**
     * The newest 100 entries of the whole Engine, never a secret
     * (`GET /vault/secrets`), only of `$type` and `$scope` when given.
     *
     * Engine: core/routes/api.php:167 -> SecretVaultController::index.
     *
     * @param  'project'|'global'|null  $scope
     * @return list<array<string, mixed>>
     */
    public function secrets(?string $type = null, ?string $scope = null): array
    {
        return Payload::objects($this->engine->get('vault/secrets', array_filter(
            ['type' => $type, 'scope' => $scope],
            static fn (?string $value): bool => $value !== null && $value !== '',
        ))->json('data'));
    }

    /**
     * One entry by its `ref`, never its secret (`GET /vault/secrets/{ref}`);
     * 404 for an unknown one.
     *
     * Engine: core/routes/api.php:175 -> SecretVaultController::show.
     *
     * @return array<string, mixed>
     */
    public function secret(string $ref): array
    {
        return Payload::object($this->engine->get('vault/secrets/'.rawurlencode($ref))->json('data'));
    }

    /**
     * Delete an entry and its secret (`DELETE /vault/secrets/{ref}`); 404 for
     * an unknown one.
     *
     * Engine: core/routes/api.php:176 -> SecretVaultController::destroy.
     *
     * @return array<string, mixed>
     */
    public function deleteSecret(string $ref): array
    {
        return Payload::object($this->engine->delete('vault/secrets/'.rawurlencode($ref))->json('data'));
    }
}
