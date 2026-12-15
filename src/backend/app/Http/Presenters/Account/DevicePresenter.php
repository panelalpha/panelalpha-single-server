<?php

namespace App\Http\Presenters\Account;

use App\Services\Account\DeviceView;
use PanelAlpha\ClientArea\Support\DemoMode;

/**
 * Shapes the device list the Client Area reads. Shaping lives here, not in the
 * controller. A demo panel shows a random address for each device, so one
 * visitor never sees another's ({@see DemoMode}).
 */
final class DevicePresenter
{
    /**
     * @return array<string, mixed>
     */
    public function present(DeviceView $device): array
    {
        return [
            'device_id' => $device->deviceId,
            'ip_address' => DemoMode::on() ? long2ip(random_int(0, 4294967295)) : $device->ipAddress,
            'browser' => $device->browser,
            'device' => $device->device,
            'last_login' => $device->lastLogin,
            'current_device' => $device->current,
            'session_id' => $device->sessionId,
        ];
    }

    /**
     * @param  list<DeviceView>  $devices
     * @return list<array<string, mixed>>
     */
    public function presentList(array $devices): array
    {
        return array_map(fn (DeviceView $device): array => $this->present($device), $devices);
    }
}
