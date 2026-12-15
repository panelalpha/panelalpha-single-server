<?php

namespace PanelAlpha\ClientArea\Http;

use Illuminate\Http\Request;
use PanelAlpha\ClientArea\Contracts\ActingAdmin;
use PanelAlpha\ClientArea\Models\ActivityLog;

/**
 * The project Logs tab entry of a Client Area request, and the payload a
 * controller hands {@see Middleware\LogActivity} for it.
 */
final class RequestActivity
{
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

    public static function userAgent(Request $request): string
    {
        return mb_substr((string) $request->userAgent(), 0, 255);
    }

    /**
     * An admin signed in as the user is recorded with the entry, so the
     * user's own logs leave it out. A failed write never fails the request.
     *
     * @param  array<array-key, mixed>|null  $payload
     */
    public function record(Request $request, string $action, mixed $userId, ?int $applicationId, ?array $payload): void
    {
        $admin = $this->actingAdmin->of($request);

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
