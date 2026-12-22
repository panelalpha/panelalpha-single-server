<?php

namespace App\Services\Notifications;

use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * The Client Area notification bell. Notifications are
 * stored by the database channel; filtering lives here, the
 * row shape in `App\Http\Presenters\Account\NotificationPresenter`.
 */
final class NotificationService
{
    /**
     * @return LengthAwarePaginator<int, \Illuminate\Notifications\DatabaseNotification>
     */
    public function paginate(User $user, int $perPage): LengthAwarePaginator
    {
        return $user->notifications()
            ->orderByDesc('created_at')
            ->paginate($perPage);
    }

    /**
     * Whether one of the user's own notifications had that id and was deleted.
     */
    public function delete(User $user, string $id): bool
    {
        return $user->notifications()->whereKey($id)->delete() > 0;
    }

    /**
     * When the user's notification was created, so "up to this one" goes by the
     * server's clock; now, when it is already gone or not stored yet (its push
     * can come first).
     */
    public function createdAt(User $user, string $id): CarbonInterface
    {
        return Carbon::parse($user->notifications()->whereKey($id)->first()->created_at ?? Carbon::now());
    }

    /**
     * Marks the unread notifications created up to `$readAt`, so a later one
     * stays unread. The stored read time is the server's, not the caller's.
     */
    public function markAsRead(User $user, CarbonInterface $readAt): void
    {
        $now = now();
        $user->unreadNotifications()
            ->where('created_at', '<=', $readAt->lessThan($now) ? $readAt : $now)
            ->update(['read_at' => $now]);
    }

    public function clear(User $user, mixed $deleteAt): void
    {
        $user->notifications()
            ->where('created_at', '<=', $deleteAt)
            ->delete();
    }

    /**
     * Marks those of the ids that are the user's own unread notifications.
     * Whether any of the ids is one of the user's notifications, read or not.
     *
     * @param  list<string>  $ids
     */
    public function markIdsAsRead(User $user, array $ids): bool
    {
        if (! $user->notifications()->whereKey($ids)->exists()) {
            return false;
        }
        $user->unreadNotifications()->whereKey($ids)->update(['read_at' => now()]);

        return true;
    }

}
