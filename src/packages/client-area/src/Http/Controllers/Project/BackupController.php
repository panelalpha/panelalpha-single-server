<?php

namespace PanelAlpha\ClientArea\Http\Controllers\Project;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use PanelAlpha\ClientArea\Contracts\ServiceDirectory;
use PanelAlpha\ClientArea\Http\EngineStream;
use PanelAlpha\ClientArea\Http\Requests\Project\AutomaticBackupRequest;
use PanelAlpha\ClientArea\Http\Requests\Project\BackupStoreRequest;
use PanelAlpha\ClientArea\Http\Requests\Project\RestoreBackupRequest;
use PanelAlpha\ClientArea\Http\Requests\Project\RestoreLatestBackupRequest;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Hosting\BackupService;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Project backups. The Engine owns the backup
 * rows and objects; the controller is thin and the service maps the old CA
 * shapes. The list and the automatic-backup read are unprivileged, as the old
 * routes were; the writes and the item download keep `wordpress.manage_backups`
 * and `wordpress.manage_auto_backup`.
 */
final class BackupController extends Controller
{
    public const string SCHEDULE_SET_BY_PLAN = 'The automatic backups of this project are set by its plan and cannot be changed.';

    public function __construct(
        private readonly BackupService $backups,
        private readonly ServiceDirectory $services,
    ) {}

    /**
     * GET /projects/{application}/wordpress/backups – the backups table, plus
     * the `meta.usage` counts the CA cards read (`Backups.vue:269`).
     */
    public function index(Application $application): JsonResponse
    {
        return response()->json($this->backups->list($application));
    }

    /**
     * POST /projects/{application}/wordpress/backups – start a manual backup.
     */
    public function store(BackupStoreRequest $request, Application $application): JsonResponse
    {
        return response()->json($this->backups->create($application, $request->validated()));
    }

    /**
     * PUT /projects/{application}/wordpress/backups/{backupId}/restore.
     */
    public function restore(RestoreBackupRequest $request, Application $application, int $backupId): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->backups->restore($application, $backupId, $request->validated())]);
    }

    /**
     * GET /projects/{application}/wordpress/backups/latest – the backup
     * "Restore Latest Backup" would restore (null when none can be), and
     * whether a restore already runs.
     */
    public function latest(Application $application): JsonResponse
    {
        return response()->json($this->backups->latest($application));
    }

    /**
     * PUT /projects/{application}/wordpress/backups/latest/restore – restore
     * the newest restorable backup; 422 while a restore runs or when there is
     * none.
     */
    public function restoreLatest(RestoreLatestBackupRequest $request, Application $application): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->backups->restoreLatest($application, $request->validated())]);
    }

    /**
     * DELETE /projects/{application}/wordpress/backups/{backupId}.
     */
    public function destroy(Application $application, int $backupId): JsonResponse
    {
        $this->backups->delete($application, $backupId);

        return response()->json(['success' => true]);
    }

    /**
     * GET /projects/{application}/wordpress/backups/{backupId}/item/{itemId}/download
     * – the CA opens this URL by hand (`BackupActionsMixin.js:439`), so the body
     * is streamed with the Engine's status and Range headers.
     */
    public function download(Request $request, Application $application, int $backupId, int $itemId): StreamedResponse|JsonResponse
    {
        $range = $request->header('Range');
        try {
            $response = $this->backups->download($application, $backupId, $itemId, is_string($range) ? $range : null);
        } catch (EngineRequestException $e) {
            if ($e->engineStatus === 416) {
                return self::rangeNotSatisfiable($e);
            }

            throw $e;
        }

        // A refused read keeps its Engine status and message.
        if ($response->status() >= 400) {
            $message = Payload::nullableString($response->json('message'));

            return response()->json(['message' => $message ?? ''], $response->status());
        }

        $headers = EngineStream::headers($response);

        // The file keeps the Engine's name (`<project>-backup-<id>-home.tar.gz`,
        // `…-database-<name>.sql.gz`, `…-manifest.json`), as 1.x kept the
        // stored object's basename.
        $filename = self::engineFilename($response->header('Content-Disposition'))
            ?? "backup-{$backupId}-item-{$itemId}";
        $headers['Content-Disposition'] = HeaderUtils::makeDisposition(
            HeaderUtils::DISPOSITION_ATTACHMENT,
            $filename,
            self::asciiFallback($filename),
        );

        return EngineStream::response($response, $headers);
    }

    /**
     * The Engine's 416 for a range past the item's end, with the item's size in
     * `Content-Range` so a resuming client knows it already has the whole file.
     */
    private static function rangeNotSatisfiable(EngineRequestException $e): JsonResponse
    {
        $headers = ['Accept-Ranges' => 'bytes'];
        $contentRange = $e->response?->header('Content-Range') ?? '';
        if (preg_match('#^bytes \*/\d+$#', $contentRange) === 1) {
            $headers['Content-Range'] = $contentRange;
        }

        return response()->json(['message' => 'The requested range is not satisfiable.'], 416, $headers);
    }

    /**
     * The file name of the Engine's `Content-Disposition` (`filename*` first),
     * without any directory part or control characters; null when it names none.
     */
    private static function engineFilename(string $disposition): ?string
    {
        if ($disposition === '') {
            return null;
        }

        $parts = HeaderUtils::combine(HeaderUtils::split($disposition, ';='));
        $extended = Payload::nullableString($parts['filename*'] ?? null);
        $name = $extended !== null && preg_match("/^utf-8''(.+)$/i", $extended, $m) === 1
            ? rawurldecode($m[1])
            : Payload::nullableString($parts['filename'] ?? null);
        if ($name === null) {
            return null;
        }

        $name = basename(str_replace('\\', '/', $name));
        $name = (string) preg_replace('/[\x00-\x1F\x7F]/u', '', $name);

        return $name === '' || $name === '.' || $name === '..' ? null : $name;
    }

    /** The plain-ASCII `filename` that goes next to `filename*`. */
    private static function asciiFallback(string $filename): string
    {
        $ascii = (string) preg_replace('/[^\x20-\x7E]/', '_', $filename);

        return str_replace(['%', '/', '\\'], '_', $ascii);
    }

    /**
     * GET /projects/{application}/wordpress/automatic-backup – the old
     * `AutomaticBackupResource` shape, from the Engine's one schedule.
     */
    public function automaticBackup(Application $application): JsonResponse
    {
        return response()->json(['data' => $this->backups->automaticBackup($application)]);
    }

    /**
     * PUT /projects/{application}/wordpress/automatic-backup.
     */
    public function updateAutomaticBackup(AutomaticBackupRequest $request, Application $application): JsonResponse
    {
        // The plan owns the schedule when it sets it or turns backups off.
        if (! $this->services->ofApplication($application)->automaticBackupsEditable) {
            throw ValidationException::withMessages(['frequency' => [self::SCHEDULE_SET_BY_PLAN]]);
        }

        $this->backups->updateAutomaticBackup($application, $request->validated());

        return response()->json(['success' => true]);
    }
}
