<?php

namespace App\Http\Controllers;

use App\Http\Presenters\Account\NotificationPresenter;
use App\Models\User;
use App\Services\Notifications\NotificationService;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;

/**
 * Client Area notification bell. Filtering lives in NotificationService, the
 * row shape in NotificationPresenter.
 */
class NotificationController extends Controller
{
    public const NOT_FOUND = 'Notification not found.';

    public function __construct(
        private readonly NotificationService $notifications,
        private readonly NotificationPresenter $presenter,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        /** @var User $user */
        $user = $this->authenticatedUser($request);
        // The CA computes `page = length / 10 + 1`, so the default page size is 10.
        $notifications = $this->notifications->paginate($user, (int) ($validated['per_page'] ?? 10));

        return response()->json([
            'data' => collect($notifications->items())
                ->map(fn (DatabaseNotification $notification) => $this->presenter->present($notification))
                ->values()
                ->all(),
            'meta' => [
                'current_page' => $notifications->currentPage(),
                'last_page' => $notifications->lastPage(),
                'per_page' => $notifications->perPage(),
                'total' => $notifications->total(),
            ],
        ]);
    }

    /**
     * DELETE /api/notifications/{id}
     */
    public function destroy(Request $request, string $id): JsonResponse
    {
        // An id that is not one of the caller's notifications is a 404 like
        // every other id-scoped delete.
        if (! $this->notifications->delete($this->authenticatedUser($request), $id)) {
            return response()->json(['message' => self::NOT_FOUND], 404);
        }

        return response()->json(['success' => true]);
    }

    /**
     * PUT /api/notifications/mark-as-read – all unread up to the notification
     * `up_to` or the time `read_at` (default now).
     */
    public function markAsRead(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'up_to' => ['nullable', 'string', 'max:64'],
            'read_at' => ['nullable', 'date'],
            'ids' => ['sometimes', 'array', 'list', 'min:1', 'max:100'],
            'ids.*' => ['string', 'max:64'],
        ]);

        // With `ids`, only the caller's own notifications are marked; when
        // none of them is the caller's, a 404 as for an id-scoped delete.
        if (array_key_exists('ids', $validated)) {
            /** @var list<string> $ids */
            $ids = $validated['ids'];
            if (! $this->notifications->markIdsAsRead($this->authenticatedUser($request), $ids)) {
                return response()->json(['message' => 'Not found'], 404);
            }

            return response()->json(['success' => true]);
        }

        $this->notifications->markAsRead($this->authenticatedUser($request), $this->upTo($request, 'read_at'));

        return response()->json(['success' => true]);
    }

    /**
     * DELETE /api/notifications – delete all up to the notification `up_to` or
     * the time `delete_at` (default now).
     */
    public function clear(Request $request): JsonResponse
    {
        $request->validate([
            'up_to' => ['nullable', 'string', 'max:64'],
            'delete_at' => ['nullable', 'date'],
        ]);

        $this->notifications->clear($this->authenticatedUser($request), $this->upTo($request, 'delete_at'));

        return response()->json(['success' => true]);
    }

    /**
     * The newest creation time a bulk change takes: the one of `up_to`, else
     * the time sent in $timeField.
     */
    private function upTo(Request $request, string $timeField): CarbonInterface
    {
        $newest = $request->string('up_to')->value();

        return $newest !== ''
            ? $this->notifications->createdAt($this->authenticatedUser($request), $newest)
            : $request->date($timeField) ?? Carbon::now();
    }
}
