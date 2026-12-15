<?php

namespace Tests\Feature\Auth;

use App\Models\Device;
use App\Models\User;
use App\Notifications\NewDeviceLogin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Events\BroadcastNotificationCreated;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * The login from a new device: the old `Login` listener
 * compared the login's IP, operating system and browser with the user's
 * remembered devices along the signals of `new_device_detection` and sent
 * `User\System\NewDeviceLogin` when none matched, except on the first login
 * ever (dev-api app/Listeners/NewDeviceDetection.php:44-127).
 *
 * Contract: an unknown device raises {@see NewDeviceLogin} – broadcast on the
 * user's `private-user.{gravatar_hash}` channel at once and kept in the bell
 * (Community mails nothing) – once per login; a known one, the first login
 * and a device matching the chosen signals raise nothing. The device is
 * remembered either way.
 */
final class NewDeviceLoginTest extends TestCase
{
    use RefreshDatabase;

    private const string ORIGIN = 'http://'.TestNetwork::LOOPBACK.':9080';

    private const string CHROME_WINDOWS = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';

    private const string FIREFOX_LINUX = 'Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0';

    private function user(?string $detection = null): User
    {
        $user = User::factory()->create(['email' => 'jane@example.com', 'password' => Hash::make('Str0ng!Passw0rd')]);
        $user->forceFill(['new_device_detection' => $detection])->save();

        return $user;
    }

    /** A device the user logged in from before: Chrome on Windows from public address 10. */
    private function knownDevice(User $user): void
    {
        Device::query()->create([
            'authenticatable_type' => $user::class,
            'authenticatable_id' => $user->id,
            'ip_address' => TestNetwork::public(10),
            'user_agent' => self::CHROME_WINDOWS,
            'browser' => 'Chrome',
            'device' => 'Windows',
            'last_login' => now()->subDay(),
        ]);
    }

    private function login(string $ip, string $userAgent): void
    {
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:225
        // CA reads: src/frontend/client-area/src/shared/session/session.api.ts:225 (the /home payload)
        $this->withHeaders(['Origin' => self::ORIGIN, 'User-Agent' => $userAgent])
            ->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/login', ['email' => 'jane@example.com', 'password' => 'Str0ng!Passw0rd', 'remember' => false])
            ->assertOk();
    }

    public function test_a_login_from_an_unknown_device_notifies_the_user_on_the_bell_and_the_user_channel(): void
    {
        Notification::fake();
        $user = $this->user();
        $this->knownDevice($user);
        $other = User::factory()->create();
        $this->knownDevice($other);

        $this->login(TestNetwork::public(77), self::FIREFOX_LINUX);

        Notification::assertNotSentTo($other, NewDeviceLogin::class);
        Notification::assertSentToTimes($user, NewDeviceLogin::class, 1);
        Notification::assertSentTo($user, NewDeviceLogin::class, function (NewDeviceLogin $notice, array $channels) use ($user): bool {
            $this->assertSame(['broadcast', 'database'], $channels);
            $this->assertSame('user.system.new_device_login', $notice->broadcastType());
            $this->assertSame('user.system.new_device_login', $notice->databaseType($user));
            $data = $notice->toArray($user);
            $this->assertSame('user.system.new_device_login', $data['type']);
            $this->assertFalse($data['is_error']);
            $this->assertTrue($data['enabled']);
            $this->assertSame('New sign-in to your account from Firefox on Linux (IP '.TestNetwork::public(77).').', $data['html_text']);
            $this->assertSame(['ip_address' => TestNetwork::public(77), 'browser' => 'Firefox', 'device' => 'Linux'], $data['device']);
            // The template's variables (old `NewDeviceLogin::getPropertyFields()`).
            $this->assertSame(['ip_address', 'browser', 'device', 'reset_password_url', 'devices_list_url'], array_keys($notice->variables()));
            $this->assertStringEndsWith('/my-account?change_password_required=true', $notice->variables()['reset_password_url']);
            $this->assertStringEndsWith('/my-account', $notice->variables()['devices_list_url']);

            return true;
        });
        // The new device is remembered, so the next login from it is known.
        $this->assertSame(2, Device::query()->where('authenticatable_id', $user->id)->count());
    }

    public function test_the_notice_is_broadcast_on_the_users_private_channel(): void
    {
        Event::fake([BroadcastNotificationCreated::class]);
        $user = $this->user();
        $this->knownDevice($user);

        $this->login(TestNetwork::public(77), self::CHROME_WINDOWS);

        Event::assertDispatched(BroadcastNotificationCreated::class, function (BroadcastNotificationCreated $event) use ($user): bool {
            $this->assertSame('user.system.new_device_login', $event->broadcastType());
            $this->assertSame(['private-user.'.$user->gravatarHash()], array_map('strval', $event->broadcastOn()));
            $this->assertSame('user.system.new_device_login', $event->broadcastWith()['type']);
            $this->assertTrue($event->broadcastWith()['enabled']);

            return true;
        });
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $user->id, 'type' => 'user.system.new_device_login']);
    }

    public function test_a_login_from_a_known_device_sends_nothing(): void
    {
        Notification::fake();
        $user = $this->user();
        $this->knownDevice($user);

        $this->login(TestNetwork::public(10), self::CHROME_WINDOWS);

        Notification::assertNothingSent();
    }

    public function test_the_first_login_ever_sends_nothing(): void
    {
        Notification::fake();
        $user = $this->user('ip');

        $this->login(TestNetwork::public(77), self::FIREFOX_LINUX);

        Notification::assertNothingSent();
        $this->assertSame(1, Device::query()->where('authenticatable_id', $user->id)->count());
    }

    /**
     * @return array<string, array{0: string|null, 1: string, 2: string, 3: bool}>
     */
    public static function signals(): array
    {
        $chrome = self::CHROME_WINDOWS;
        $chromeLinux = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';
        $firefoxWindows = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:133.0) Gecko/20100101 Firefox/133.0';

        return [
            'unset is all three: a new address' => [null, TestNetwork::public(77), $chrome, true],
            'ip: the same address, another browser' => ['ip', TestNetwork::public(10), self::FIREFOX_LINUX, false],
            'ip: another address' => ['ip', TestNetwork::public(77), $chrome, true],
            'device, browser: another address' => ['device, browser', TestNetwork::public(77), $chrome, false],
            'device, browser: another system' => ['device, browser', TestNetwork::public(10), $chromeLinux, true],
            'browser: another system' => ['browser', TestNetwork::public(77), $chromeLinux, false],
            'device: another browser' => ['device', TestNetwork::public(77), $firefoxWindows, false],
            'ip, device: another browser' => ['ip, device', TestNetwork::public(10), $firefoxWindows, false],
            'ip, browser: another address' => ['ip, browser', TestNetwork::public(77), $chrome, true],
        ];
    }

    #[DataProvider('signals')]
    public function test_the_users_detection_signals_decide_what_a_new_device_is(?string $detection, string $ip, string $userAgent, bool $notified): void
    {
        Notification::fake();
        $user = $this->user($detection);
        $this->knownDevice($user);

        $this->login($ip, $userAgent);

        $notified
            ? Notification::assertSentToTimes($user, NewDeviceLogin::class, 1)
            : Notification::assertNotSentTo($user, NewDeviceLogin::class);
    }

    public function test_the_bell_text_escapes_the_user_agent_labels(): void
    {
        $user = $this->user();
        $notice = new NewDeviceLogin('<b>'.TestNetwork::public(77).'</b>', null, null);

        $data = $notice->toArray($user);

        $this->assertSame('New sign-in to your account from unknown browser on unknown device (IP &lt;b&gt;'.TestNetwork::public(77).'&lt;/b&gt;).', $data['html_text']);
    }

    public function test_the_change_password_link_opens_the_password_form_of_my_account(): void
    {
        // My Account opens its Change password form for this flag; the reset page needs a mailed token.
        $variables = (new NewDeviceLogin(TestNetwork::public(77), 'Firefox', 'Linux'))->variables();

        $this->assertSame($variables['devices_list_url'].'?change_password_required=true', $variables['reset_password_url']);
    }
}
