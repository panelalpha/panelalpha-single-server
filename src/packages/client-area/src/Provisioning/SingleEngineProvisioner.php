<?php

namespace PanelAlpha\ClientArea\Provisioning;

use PanelAlpha\ClientArea\Support\DemoMode;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Carbon;
use PanelAlpha\ClientArea\Contracts\ApplicationProvisioner;
use PanelAlpha\EngineClient\Api\ProjectsApi;
use PanelAlpha\EngineClient\Contracts\EngineResolver;
use PanelAlpha\EngineClient\EngineConnection;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * Community: create the project on the one Engine (async POST /projects → 202 +
 * Task; the typed body on an Engine that takes it, ProjectsApi::create())
 * and record a 'pending' local row right away, so the CA can show the project
 * while the Engine builds it. The next sync fills in the rest.
 *
 * There is no ownership to record in Community – $owner is unused. The row
 * records that the panel asked for the project (`panel_created_at`).
 */
final class SingleEngineProvisioner implements ApplicationProvisioner
{
    public function __construct(private readonly EngineResolver $engines) {}

    public function provision(Authenticatable $owner, ProvisionRequest $request): ProvisionResult
    {
        // A demo panel makes, deploys or removes no project ({@see DemoMode}).
        DemoMode::refuse();

        if ($request->restoreFrom !== null) {
            return $this->restore($request->restoreFrom, $request);
        }

        // A replacement is made on the Engine of the row it replaces
        // (ProvisionRequest::$replaces); Community has that one Engine.
        $engineId = $request->replaces !== null ? $request->replaces->engine_id : EngineConnection::DEFAULT_ID;
        $request->assertServer($engineId);
        $projects = new ProjectsApi($this->engines->forEngine($engineId));
        // A copy takes only its name and domain (ProvisionRequest::$copyOf).
        $response = $request->copyOf !== null
            ? $projects->copy($request->copyOf->engineProject(), true, $request->copyParams())
            : $projects->create($request->toEnginePayload());

        $task = (array) $response->json('data');
        $username = $task['username'] ?? $request->username;
        if (! is_string($username) || $username === '') {
            throw new EngineRequestException($response->status(), 'The Engine did not return the new project username.', $response);
        }

        // The Engine allocates the main domain inside the create task and
        // returns it in `details.domain` (ProjectCreator::queue); a files-source
        // onboarding has no requested domain, and the CA's lost-response
        // recovery matches the new row by domain.
        $details = Payload::object($task['details'] ?? null);
        $domain = $request->domain;
        if ($domain === null) {
            $allocated = Payload::nullableString($details['domain'] ?? null);
            if ($allocated !== null && $allocated !== '') {
                $domain = $allocated;
            }
        }

        // The panel knows the kind it asked for, so
        // the created row carries `type = custom` at once (a classic or container
        // project is custom until the WordPress probe refines it), so the
        // kind-gated actions (rename, staging, copy, push) work at once.
        // The panel asked for this project, so panel-wide defaults (the
        // automatic-backup schedule) apply to it, unlike a mirrored one.
        $application = Application::query()->firstOrCreate(
            ['engine_id' => $engineId, 'engine_username' => $username],
            ['domain' => $domain, 'status' => 'pending', 'engine_created_at' => Carbon::now(), 'panel_created_at' => Carbon::now(), 'type' => $request->copyOf->type ?? Application::TYPE_CUSTOM],
        );

        return new ProvisionResult($application, Payload::int($task['id'] ?? null));
    }

    /**
     * A project made from a backup (ProvisionRequest::$restoreFrom): the
     * Engine creates it at the 202 and restores the backup into it in a task,
     * so the row is recorded `pending` with the source's type, as a copy's.
     * Community has no plan, so no limits go with it.
     */
    private function restore(BackupSource $source, ProvisionRequest $request): ProvisionResult
    {
        $engineId = $source->engineId();
        $answer = $source->restoreInto($this->engines->forEngine($engineId), $request->restoreParams());

        $username = Payload::nullableString($answer['project']['username'] ?? null) ?? $request->username;
        if ($username === null || $username === '') {
            throw new \RuntimeException('The Engine did not return the new project username.');
        }
        $domain = Payload::nullableString($answer['project']['domain'] ?? null) ?? $request->domain;

        $application = Application::query()->firstOrCreate(
            ['engine_id' => $engineId, 'engine_username' => $username],
            ['domain' => $domain, 'status' => 'pending', 'engine_created_at' => Carbon::now(), 'panel_created_at' => Carbon::now(), 'type' => $source->type()],
        );

        return new ProvisionResult($application, $answer['task_id']);
    }
}
