<?php

namespace PanelAlpha\ClientArea\Http\Controllers\Hosting;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use PanelAlpha\ClientArea\Hosting\CronJobService;
use PanelAlpha\ClientArea\Hosting\ServerAccountService;
use PanelAlpha\ClientArea\Hosting\SftpAccessTypes;
use PanelAlpha\ClientArea\Http\Requests\Hosting\CronJobRequest;
use PanelAlpha\ClientArea\Http\Requests\Hosting\FtpAccountStoreRequest;
use PanelAlpha\ClientArea\Http\Requests\Hosting\FtpAccountUpdateRequest;
use PanelAlpha\ClientArea\Http\Requests\Hosting\SftpAccessTypeRequest;
use PanelAlpha\ClientArea\Http\Requests\Hosting\SftpAccountStoreRequest;
use PanelAlpha\ClientArea\Http\Requests\Hosting\SftpAccountUpdateRequest;
use PanelAlpha\ClientArea\Http\RequestActivity;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * FTP / SFTP / cron hosting pages for one server account,
 * backed by the Engine's `E:/ftp-accounts`, `E:/sftp-accounts` and `E:/cron-jobs`.
 */
final class AccountsController extends Controller
{
    public function __construct(
        private readonly ServerAccountService $service,
        private readonly CronJobService $cronJobs,
        private readonly SftpAccessTypes $accessTypes,
    ) {}

    public function ftpAccounts(Application $application): JsonResponse
    {
        return response()->json($this->service->ftpAccounts($application));
    }

    public function createFtpAccount(FtpAccountStoreRequest $request, Application $application): JsonResponse
    {
        self::nameAccount(Payload::string($request->validated()['user'] ?? ''));

        return $this->created($this->service->createFtpAccount($application, $request->validated(), $request->user()));
    }

    public function updateFtpAccount(FtpAccountUpdateRequest $request, Application $application, string $user): JsonResponse
    {
        self::nameAccount($user);
        $this->service->updateFtpAccount($application, $user, $request->validated());

        return response()->json(['success' => true]);
    }

    public function deleteFtpAccount(Application $application, string $user): JsonResponse
    {
        self::nameAccount($user);
        $this->service->deleteFtpAccount($application, $user);

        return response()->json(['success' => true]);
    }

    public function ftpServerInfo(Application $application): JsonResponse
    {
        return response()->json($this->service->ftpServerInfo($application));
    }

    public function sftpAccounts(Application $application): JsonResponse
    {
        return response()->json($this->service->sftpAccounts($application));
    }

    public function createSftpAccount(SftpAccountStoreRequest $request, Application $application): JsonResponse
    {
        self::nameAccount(Payload::string($request->validated()['username'] ?? ''));

        return $this->created($this->service->createSftpAccount($application, $request->validated(), $request->user()));
    }

    public function updateSftpAccount(SftpAccountUpdateRequest $request, Application $application, string $user): JsonResponse
    {
        self::nameAccount($user);
        $this->service->updateSftpAccount($application, $user, $request->validated());

        return response()->json(['success' => true]);
    }

    public function deleteSftpAccount(Application $application, string $user): JsonResponse
    {
        self::nameAccount($user);
        $this->service->deleteSftpAccount($application, $user);

        return response()->json(['success' => true]);
    }

    public function sftpServerInfo(Application $application): JsonResponse
    {
        return response()->json($this->service->sftpServerInfo($application));
    }

    /**
     * POST /server-accounts/{id}/sftp-accounts/disconnect-all – ends every open
     * session through the Engine `sftp-accounts/kill-sessions`. The old route's
     * privilege is `hosting.manage_sftp`.
     */
    public function disconnectAllSftpSessions(Application $application): JsonResponse
    {
        $this->service->disconnectAllSftpSessions($application);

        return response()->json(['success' => true]);
    }

    /**
     * POST /server-accounts/{id}/sftp-accounts/set-access-type – `ssh` or `sftp`
     * for the project's accounts, where its server and its plan allow it.
     */
    public function setSftpAccessType(SftpAccessTypeRequest $request, Application $application): JsonResponse
    {
        $this->accessTypes->change($application, Payload::string($request->validated()['access_type'] ?? ''));

        return response()->json(['success' => true]);
    }

    public function cronJobs(Application $application): JsonResponse
    {
        return response()->json($this->cronJobs->cronJobs($application));
    }

    public function createCronJob(CronJobRequest $request, Application $application): JsonResponse
    {
        self::nameCronJob($request);
        // `data`: the new job with its `hash`, for a client that edits or deletes it next.
        return self::withJob($this->cronJobs->createCronJob($application, $request->validated()));
    }

    public function updateCronJob(CronJobRequest $request, Application $application, string $hash): JsonResponse
    {
        self::nameCronJob($request);
        // `data`: the job as it is now; its `hash` follows the job's line, so an update changes it.
        return self::withJob($this->cronJobs->updateCronJob($application, $hash, $request->validated()));
    }

    public function deleteCronJob(Application $application, string $hash): JsonResponse
    {
        $this->cronJobs->deleteCronJob($application, $hash);

        return response()->json(['success' => true]);
    }

    /**
     * The activity entry names the account it changed; the Admin Area's
     * activity list shows it next to the project. Never the password or key.
     */
    private static function nameAccount(string $username): void
    {
        if ($username !== '') {
            RequestActivity::attach(['username' => $username]);
        }
    }

    /**
     * The activity entry names the job by its schedule and command, as the
     * cron jobs list shows it.
     */
    private static function nameCronJob(CronJobRequest $request): void
    {
        $validated = $request->validated();
        $command = Payload::string($validated['command'] ?? '');
        if ($command === '') {
            return;
        }
        $schedule = array_map(
            static fn (string $field): string => Payload::string($validated[$field] ?? ''),
            ['minute', 'hour', 'day_of_month', 'month', 'day_of_week'],
        );

        RequestActivity::attach([
            'command' => mb_substr($command, 0, 255),
            'schedule' => trim(implode(' ', $schedule)),
        ]);
    }

    /**
     * `{success: true}`, with the job as it is now when the Engine answered it.
     *
     * @param  array<string, mixed>|null  $job
     */
    private static function withJob(?array $job): JsonResponse
    {
        return response()->json(['success' => true, ...($job === null ? [] : ['data' => $job])]);
    }

    /**
     * A create the Engine is still finishing is under way, not failed: 202
     * with `pending`, as an SSL order the Engine is still working on.
     */
    private function created(bool $confirmed): JsonResponse
    {
        if ($confirmed) {
            return response()->json(['success' => true]);
        }

        return response()->json(['success' => true, 'pending' => true, 'message' => ServerAccountService::ACCOUNT_CREATE_PENDING], 202);
    }
}
