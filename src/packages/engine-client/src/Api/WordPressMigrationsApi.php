<?php

namespace PanelAlpha\EngineClient\Api;

use PanelAlpha\EngineClient\EngineClient;
use PanelAlpha\EngineClient\Support\Payload;

/**
 * The Engine's WordPress site import (Engine 2.2.0). Engine-wide routes under
 * `/wordpress/migrations`, all answering a **bare** JSON object (no `data`
 * envelope).
 *
 * Body of `test` and `start`: `{url, method?: wp_admin, login_url?,
 * username, password, source_ip?, domain?, project?, project_name?}`
 * (`WordpressMigrationStoreRequest::rulesFor`). The panel sends only
 * `wp_admin`: the Engine logs into the source's wp-admin and installs the
 * migrator plugin there itself.
 */
final class WordPressMigrationsApi
{
    public function __construct(readonly EngineClient $engine) {}

    /**
     * The connection test: `{ok: true, url, login_url, rest_mode,
     * wordpress_version, domain}` or `{ok: false, error_type, message}` – a
     * failed source is a 200, not an exception; only invalid input is a 422.
     *
     * Engine: core/app/Http/Controllers/WordpressMigrationController.php:194 -> test
     * (`SourceProbe::run`, `ImportDomainCheck`).
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function test(array $body): array
    {
        return Payload::object($this->engine->withTimeout(self::SOURCE_TIMEOUT_SECONDS)->post('wordpress/migrations/test', $body)->json());
    }

    /**
     * Start an import (202): the migration status `{id, status, steps,
     * progress, target_project, target_domain, …}`. Target refusals are 422
     * `problems[].code` (`domain_taken`, `project_not_empty`, …).
     *
     * Engine: core/app/Http/Controllers/WordpressMigrationController.php:125 -> store
     * (`WordpressMigration::toStatusArray`).
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function start(array $body): array
    {
        return Payload::object($this->engine->withTimeout(self::SOURCE_TIMEOUT_SECONDS)->post('wordpress/migrations', $body)->json());
    }

    /**
     * Engine: core/app/Http/Controllers/WordpressMigrationController.php:319 -> show.
     *
     * @return array<string, mixed>
     */
    public function show(int $id): array
    {
        return Payload::object($this->engine->get('wordpress/migrations/'.$id)->json());
    }

    /**
     * Resume a failed (or stale) import (202); 409 when it may not resume.
     *
     * Engine: core/app/Http/Controllers/WordpressMigrationController.php:366 -> resume.
     *
     * @return array<string, mixed>
     */
    public function resume(int $id): array
    {
        return Payload::object($this->engine->post('wordpress/migrations/'.$id.'/resume')->json());
    }

    /**
     * Cancel an import and remove what it made (202); 409 once completed or
     * already cancelled.
     *
     * Engine: core/app/Http/Controllers/WordpressMigrationController.php:345 -> cancel.
     *
     * @return array<string, mixed>
     */
    public function cancel(int $id): array
    {
        return Payload::object($this->engine->post('wordpress/migrations/'.$id.'/cancel')->json());
    }

    /**
     * Delete an ended import's record (204); 409 while it still runs.
     *
     * Engine: core/app/Http/Controllers/WordpressMigrationController.php:374 -> destroy.
     */
    public function delete(int $id): void
    {
        $this->engine->delete('wordpress/migrations/'.$id);
    }

    /**
     * The test and the start contact the source site (and the start resolves
     * its target) synchronously; give them more than the default 30 s.
     */
    public const int SOURCE_TIMEOUT_SECONDS = 120;
}
