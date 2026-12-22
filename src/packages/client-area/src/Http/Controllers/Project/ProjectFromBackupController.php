<?php

namespace PanelAlpha\ClientArea\Http\Controllers\Project;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use PanelAlpha\ClientArea\Http\RequestActivity;
use PanelAlpha\ClientArea\Http\Concerns\ResolvesAuthenticatedUser;
use PanelAlpha\ClientArea\Http\Presenters\ProjectPresenter;
use PanelAlpha\ClientArea\Http\Requests\Project\ProjectFromBackupRequest;
use PanelAlpha\ClientArea\Projects\ProjectFromBackupService;
use PanelAlpha\ClientArea\Projects\StoredBackupFailure;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * The new-site wizard's "Create from backup" ({@see ProjectFromBackupService}).
 */
final class ProjectFromBackupController extends Controller
{
    use ResolvesAuthenticatedUser;

    public function __construct(
        private readonly ProjectFromBackupService $fromBackup,
        private readonly ProjectPresenter $presenter,
    ) {}

    /**
     * GET /backups/restorable – the backups the user can create a project
     * from (old `BackupController::restorable`).
     */
    public function restorable(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->fromBackup->restorable($this->authenticatedUser($request))]);
    }

    /**
     * POST /projects/from-backup – the new project, answered at once with its
     * row (`pending`) like the wizard's other installs; the restore runs on the
     * Engine and ends with `user.instance.installation_finished|failed`. A
     * backup restored on another server than its own also answers `meta`
     * (`restored_on_other_server`, `not_restored`, `note`).
     */
    public function store(ProjectFromBackupRequest $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $params = $request->validated();

        $result = $this->fromBackup->create($user, [
            'service_id' => (int) Payload::int($params['service_id'] ?? null),
            'instance_id' => Payload::int($params['instance_id'] ?? null),
            'backup_id' => (int) Payload::int($params['backup_id'] ?? null),
            'domain' => Payload::nullableString($params['domain'] ?? null),
            'name' => Payload::nullableString($params['name'] ?? null),
        ]);

        RequestActivity::about($result->application);
        $answer = ['data' => $this->presenter->present($result->application->refresh(), $user)];
        // A restore onto another server brings the files, the databases and one
        // domain: the answer says what this backup's project had beside them.
        $stored = $result->restoredFrom?->stored;
        if ($stored !== null) {
            $notRestored = $stored->backup->notRestored();
            $answer['meta'] = [
                'restored_on_other_server' => true,
                'not_restored' => $notRestored,
                'note' => StoredBackupFailure::note($notRestored),
            ];
        }

        return response()->json($answer, 202);
    }
}
