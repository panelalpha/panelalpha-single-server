<?php

namespace PanelAlpha\ClientArea\Http;

use Illuminate\Http\Request;
use PanelAlpha\ClientArea\Contracts\ActingAdmin;
use PanelAlpha\ClientArea\Models\ActivityLog;
use PanelAlpha\ClientArea\Models\Application;

/**
 * The project Logs tab entry of a Client Area request, and the payload a
 * controller hands {@see Middleware\LogActivity} for it.
 */
final class RequestActivity
{
    private const string PROJECT = 'activity_project';

    public function __construct(private readonly ActingAdmin $actingAdmin) {}

    /**
     * How a payload names a project; the activity presenters and the Admin
     * Area's logs read the old panel's model key.
     */
    public static function projectKey(int $applicationId): string
    {
        return 'App\\Models\\Application:'.$applicationId;
    }

    /**
     * The payload {@see Middleware\LogActivity} writes for this request. A
     * FormRequest copies the attribute bag, so it goes on the canonical request
     * the middleware reads.
     *
     * @param  array<array-key, mixed>  $payload
     */
    public static function attach(array $payload): void
    {
        request()->attributes->set('activity', $payload);
    }

    /**
     * The project of a request whose route names none: the onboarding makes or
     * fills one its answer is about.
     */
    public static function about(Application $application): void
    {
        request()->attributes->set(self::PROJECT, $application);
    }

    public static function projectOf(Request $request): ?Application
    {
        return self::project($request->route('application')) ?? self::project($request->attributes->get(self::PROJECT));
    }

    private static function project(mixed $value): ?Application
    {
        return $value instanceof Application ? $value : null;
    }

    public static function userAgent(Request $request): string
    {
        return mb_substr((string) $request->userAgent(), 0, 255);
    }

    /**
     * @return array{admin_id: int|null}|null
     */
    public function actingAdmin(Request $request): ?array
    {
        return $this->actingAdmin->of($request);
    }

    /**
     * An admin signed in as the user is recorded with the entry, so the
     * user's own logs leave it out. A failed write never fails the request.
     *
     * `$admin` is for a request that ended the admin's acting (a sign-out).
     *
     * @param  array<array-key, mixed>|null  $payload
     * @param  array{admin_id: int|null}|null  $admin
     */
    public function record(Request $request, string $action, mixed $userId, ?int $applicationId, ?array $payload, ?array $admin = null): void
    {
        $admin ??= $this->actingAdmin($request);

        try {
            ActivityLog::query()->create([
                'admin_as_user' => $admin !== null ? true : null,
                'admin_id' => $admin['admin_id'] ?? null,
                'action' => $action,
                'user_id' => $userId,
                'application_id' => $applicationId,
                'request_method' => $request->method(),
                'request_uri' => mb_substr($request->getPathInfo(), 0, 255),
                'ip_address' => $request->ip(),
                'payload' => $payload,
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
