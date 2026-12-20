<?php

namespace App\Services\Account;

use App\Models\Device;
use App\Models\User;
use App\Notifications\NewDeviceLogin;
use App\Support\ClientAreaSessions;
use App\Support\DeviceDetection;
use App\Support\UserAgent;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * Logged-in devices / session management.
 *
 * Live logins come from the `sessions` table (Sanctum session driver); the
 * parsed fingerprints live in `devices` so a session can be matched to a
 * remembered device and forgotten. All of that matching lives here so the
 * controller only validates and shapes the response.
 */
final class DeviceService
{
    /**
     * The user's live sessions, each joined to its remembered device (created
     * on first sight so "forget" can find it later). Only the user's Client
     * Area sign-ins: an Admin Area session of the admin with the same id is
     * not the user's. Remembered devices without a live session are listed
     * too, as in 1.x.
     *
     * @return list<DeviceView>
     */
    public function forUser(User $user, string $currentSessionId): array
    {
        $sessions = ClientAreaSessions::ofUser($user->id);
        $devices = Device::query()
            ->where('authenticatable_type', $user::class)
            ->where('authenticatable_id', $user->id)
            ->get();

        $rows = array_map(fn (object $session): DeviceView => $this->sessionRow($user, $devices, $session, $currentSessionId), $sessions);

        return [...$rows, ...self::rememberedRows($devices, array_column($rows, 'deviceId'))];
    }

    /**
     * @param  Collection<int, Device>  $devices
     */
    private function sessionRow(User $user, Collection $devices, object $session, string $currentSessionId): DeviceView
    {
        $sessionId = Payload::nullableString($session->id ?? null);
        $ipAddress = Payload::nullableString($session->ip_address ?? null);
        $userAgent = Payload::nullableString($session->user_agent ?? null);
        $parsed = UserAgent::parse($userAgent);
        $device = $this->deviceOf($user, $devices, $ipAddress, $userAgent, $parsed);

        return new DeviceView(
            deviceId: $device->id,
            sessionId: $sessionId,
            ipAddress: $ipAddress,
            browser: $parsed['browser'],
            device: $parsed['device'],
            lastLogin: $device->last_login?->diffForHumans(),
            current: $sessionId === $currentSessionId,
        );
    }

    /**
     * The remembered device with the session's address, browser and device,
     * else a new one.
     *
     * @param  Collection<int, Device>  $devices
     * @param  array{browser: ?string, device: ?string}  $parsed
     */
    private function deviceOf(User $user, Collection $devices, ?string $ipAddress, ?string $userAgent, array $parsed): Device
    {
        return $devices->first(fn (Device $d) => $d->ip_address === $ipAddress
            && $d->browser === $parsed['browser']
            && $d->device === $parsed['device'])
            ?? Device::query()->create([
                'authenticatable_type' => $user::class,
                'authenticatable_id' => $user->id,
                'ip_address' => $ipAddress,
                'user_agent' => $userAgent,
                'browser' => $parsed['browser'],
                'device' => $parsed['device'],
                'detection' => $user->new_device_detection,
                'last_login' => now(),
            ]);
    }

    /**
     * @param  Collection<int, Device>  $devices
     * @param  list<int|null>  $listed  the devices of the live sessions
     * @return list<DeviceView>
     */
    private static function rememberedRows(Collection $devices, array $listed): array
    {
        $rows = [];
        foreach ($devices as $device) {
            if (in_array($device->id, $listed, true)) {
                continue;
            }

            $rows[] = new DeviceView(
                deviceId: $device->id,
                sessionId: null,
                ipAddress: $device->ip_address,
                browser: $device->browser,
                device: $device->device,
                lastLogin: $device->last_login?->diffForHumans(),
                current: false,
            );
        }

        return $rows;
    }

    /**
     * Record the login on the request's device fingerprint, creating the row if
     * this is the first time the device is seen, and tell the user when the
     * signals they chose do not know the device.
     */
    public function touch(User $user, Request $request): void
    {
        $parsed = UserAgent::parse($request->userAgent());
        $ipAddress = $request->ip();
        $unknown = $this->isUnknownDevice($user, $ipAddress, $parsed);

        $device = Device::query()->firstOrCreate(
            [
                'authenticatable_type' => $user::class,
                'authenticatable_id' => $user->id,
                'ip_address' => $request->ip(),
                'browser' => $parsed['browser'],
                'device' => $parsed['device'],
            ],
            [
                'user_agent' => $request->userAgent(),
                'detection' => $user->new_device_detection,
                'last_login' => now(),
            ],
        );

        $device->update(['last_login' => now()]);

        if ($unknown) {
            $user->notify(new NewDeviceLogin((string) $ipAddress, $parsed['browser'], $parsed['device']));
        }
    }

    /**
     * No remembered device matches the signals of the user's
     * `new_device_detection` (unset: all three), as in 1.x. The first login
     * ever announces nothing: a user without a remembered device never logged in.
     *
     * @param  array{browser: ?string, device: ?string}  $parsed
     */
    private function isUnknownDevice(User $user, ?string $ipAddress, array $parsed): bool
    {
        $devices = Device::query()
            ->where('authenticatable_type', $user::class)
            ->where('authenticatable_id', $user->id);
        if (! (clone $devices)->exists()) {
            return false;
        }

        $columns = [
            'ip' => ['ip_address', $ipAddress],
            'device' => ['device', $parsed['device']],
            'browser' => ['browser', $parsed['browser']],
        ];
        foreach (DeviceDetection::signals(Payload::nullableString($user->new_device_detection)) as $signal) {
            [$column, $value] = $columns[$signal];
            $devices->where($column, $value);
        }

        return ! $devices->exists();
    }

    /**
     * Forget a device: delete its fingerprint and end its session if it is
     * still open.
     *
     * @return bool true when the ended session is the caller's own (204)
     */
    public function forget(User $user, int $deviceId, string $currentSessionId): bool
    {
        $device = Device::query()
            ->whereKey($deviceId)
            ->where('authenticatable_type', $user::class)
            ->where('authenticatable_id', $user->id)
            ->firstOrFail();

        // A browser keeps several sessions with the same fingerprint; forgetting
        // the device ends all of them: those of its IP with the device row's
        // user agent, and those the list shows under the device ({@see forUser()},
        // matched on the parsed browser, since the version string changes).
        $sessions = array_values(array_filter(
            ClientAreaSessions::ofUser($user->id, static fn ($rows) => $rows->where('ip_address', $device->ip_address)),
            static function (object $row) use ($device): bool {
                $userAgent = Payload::nullableString($row->user_agent ?? null);
                if ($userAgent === $device->user_agent) {
                    return true;
                }
                $parsed = UserAgent::parse($userAgent);

                return $parsed['browser'] === $device->browser && $parsed['device'] === $device->device;
            },
        ));

        $endedCurrent = in_array($currentSessionId, array_map(static fn (object $row): string => Payload::string($row->id ?? null), $sessions), true);
        ClientAreaSessions::end($sessions);

        $device->delete();

        // Always invalidate the remember cookie: a remembered device without a
        // live session must be logged out too.
        $user->forceFill(['remember_token' => null])->save();

        return $endedCurrent;
    }

    /**
     * End one session by id.
     *
     * @return bool true when the ended session is the caller's own (204)
     *
     * @throws ValidationException when the session is not the user's
     */
    public function logout(User $user, string $sessionId, string $currentSessionId): bool
    {
        $sessions = ClientAreaSessions::ofUser($user->id, static fn ($rows) => $rows->where('id', $sessionId));

        if ($sessions === []) {
            throw ValidationException::withMessages(['session_id' => ['Invalid value']]);
        }

        ClientAreaSessions::end($sessions);

        // Invalidate the remember cookie too, as 1.x did.
        $user->forceFill(['remember_token' => null])->save();

        return $sessionId === $currentSessionId;
    }
}
