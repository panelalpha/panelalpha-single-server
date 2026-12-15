<?php

namespace Tests\Feature\Auth;

use App\Actions\Fortify\UpdateUserPassword;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\ResetsUserPasswords;
use App\Http\Controllers\Auth\ForgotPasswordController;
use App\Http\Controllers\Auth\NewPasswordController;
use App\Http\Responses\PasswordResetRefusedResponse;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\MailManager;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/**
 * The password reset routes: forgot-password, reset-password.
 * @see packages/api/routes/api.php:766,770 (old forgot/reset routes)
 */
class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_forgot_password_sends_the_client_area_reset_mail(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'user@example.com']);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:276
        // CA reads: src/frontend/client-area/src/shared/ui/language/LanguageSwitcher.vue:188 (`response.data.message`)
        $this->postJson('/api/forgot-password', ['email' => 'user@example.com'])
            ->assertOk()
            ->assertJsonStructure(['message']);

        Notification::assertSentTo($user, ResetPassword::class);
    }

    public function test_the_community_reset_mail_links_to_the_client_area_reset_screen(): void
    {
        config(['app.url' => 'https://panel.example.com/']);
        $user = User::factory()->create(['email' => 'user@example.com']);

        // Community has no notification templates (`NoNotificationTemplates`): Laravel's text, the CA link.
        $mail = (new ResetPassword('secret-token'))->toMail($user);

        $this->assertInstanceOf(MailMessage::class, $mail);
        $this->assertSame('Reset your password', $mail->subject);
        $this->assertSame('https://panel.example.com/password-reset/change?token=secret-token&email=user%40example.com', $mail->actionUrl);
    }

    public function test_reset_mail_link_uses_the_stored_panel_url_or_app_url(): void
    {
        config(['app.url' => 'https://panel.example.test']);
        $user = User::factory()->create(['email' => 'user@example.com']);
        $notification = new ResetPassword('tok');

        $this->assertStringStartsWith(
            'https://panel.example.test/password-reset/change?token=tok',
            (string) $notification->toMail($user)->actionUrl,
        );

        Setting::set('userapp.url', 'https://new.example.com:8443');

        $this->assertStringStartsWith(
            'https://new.example.com:8443/password-reset/change?token=tok',
            (string) $notification->toMail($user)->actionUrl,
        );
    }

    /**
     * The whole reset, as the panel runs it – the request queues
     * the mail, the worker sends it through the mailer, the link carries a
     * token the broker stored, and that token sets the new password.
     */
    public function test_a_requested_reset_mail_is_delivered_and_its_link_resets_the_password(): void
    {
        config(['queue.default' => 'database', 'mail.default' => 'array']);
        $user = User::factory()->create(['email' => 'user@example.com', 'password' => 'Old-Password1!']);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:276
        $this->postJson('/api/forgot-password', ['email' => 'user@example.com'])->assertOk();

        $this->assertDatabaseHas('password_reset_tokens', ['email' => 'user@example.com']);
        $this->assertDatabaseCount('jobs', 1);
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'default', '--once' => true, '--tries' => 1])->assertSuccessful();
        $this->assertDatabaseCount('failed_jobs', 0);

        $messages = app(MailManager::class)->mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $email = $messages[0]->getOriginalMessage();
        $this->assertInstanceOf(Email::class, $email);
        $this->assertSame('user@example.com', $email->getTo()[0]->getAddress());
        $this->assertSame(1, preg_match('~/password-reset/change\?token=([A-Za-z0-9]+)&amp;email=user%40example\.com~', (string) $email->getHtmlBody(), $link));

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:295
        $this->postJson('/api/reset-password', [
            'token' => $link[1],
            'email' => 'user@example.com',
            'password' => 'New-Password1!',
            'password_confirmation' => 'New-Password1!',
        ])->assertOk();
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => 'user@example.com']);

        // The new password is the account's; the old one no longer is.
        $this->assertTrue(Hash::check('New-Password1!', $user->fresh()->password));
        $this->assertFalse(Hash::check('Old-Password1!', $user->fresh()->password));
    }

    public function test_forgot_password_while_logged_in_answers_json_without_a_redirect(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'user@example.com']);

        // An open session must not get the old `guest` 302 redirect, nor a
        // success that promises a link nobody sends.
        $this->actingAs($user)
// CA: src/frontend/client-area/src/shared/session/session.api.ts:276
            ->postJson('/api/forgot-password', ['email' => 'user@example.com'])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/auth/login/forgot-password-outcome.ts:48 (`errors.email[0]` becomes the error alert)
            ->assertJsonPath('errors.email.0', 'You are signed in. Sign out, then ask for the reset link again.');

        Notification::assertNothingSent();
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => 'user@example.com']);
    }

    public function test_forgot_password_is_rate_limited(): void
    {
        Notification::fake();
        User::factory()->create(['email' => 'user@example.com']);

        for ($attempt = 0; $attempt < 6; $attempt++) {
            // CA: src/frontend/client-area/src/shared/session/session.api.ts:276
            $this->postJson('/api/forgot-password', ['email' => 'user@example.com']);
        }

        // throttle:6,1 per IP.
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:276
        $this->postJson('/api/forgot-password', ['email' => 'user@example.com'])
            ->assertStatus(429);
    }

    public function test_forgot_password_answers_a_known_and_an_unknown_email_the_same(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'user@example.com']);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:276
        $known = $this->postJson('/api/forgot-password', ['email' => 'user@example.com'])->assertOk();
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:276
        $unknown = $this->postJson('/api/forgot-password', ['email' => 'nobody@example.com'])->assertOk();

        // The form must not answer whether an account exists: same status and the same body.
        $this->assertSame($known->json(), $unknown->json());
        // CA reads: src/frontend/client-area/src/shared/ui/language/LanguageSwitcher.vue:188 (`response.data.message`)
        $known->assertJsonPath('message', 'If an account exists for that e-mail address, we have sent it a link to reset the password.');

        // Only the address that has an account is mailed.
        Notification::assertSentToTimes($user, ResetPassword::class, 1);
    }

    public function test_forgot_password_answers_a_throttled_email_the_same(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'user@example.com']);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:276
        $first = $this->postJson('/api/forgot-password', ['email' => 'user@example.com'])->assertOk();
        // The broker's 60 s throttle keeps the second link back; the answer must not show it.
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:276
        $second = $this->postJson('/api/forgot-password', ['email' => 'user@example.com'])->assertOk();

        $this->assertSame($first->json(), $second->json());
        Notification::assertSentToTimes($user, ResetPassword::class, 1);
    }

    public function test_forgot_password_refuses_a_malformed_email(): void
    {
        Notification::fake();

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:276
        // CA reads: src/frontend/client-area/src/views/auth/LoginView.vue:456 (`error.response.data.errors.email[0]`)
        $this->postJson('/api/forgot-password', ['email' => 'not-an-email'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');

        Notification::assertNothingSent();
    }

    public function test_the_reset_mail_leaves_the_request_on_the_queue(): void
    {
        Queue::fake();
        Mail::fake();
        User::factory()->create(['email' => 'user@example.com']);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:276
        $this->postJson('/api/forgot-password', ['email' => 'user@example.com'])
            ->assertOk()
            // CA reads: src/frontend/client-area/src/shared/ui/language/LanguageSwitcher.vue:188 (`response.data.message`)
            ->assertJsonPath('message', 'If an account exists for that e-mail address, we have sent it a link to reset the password.');

        // The request queues the mail; the panel's worker sends it.
        Queue::assertPushed(
            SendQueuedNotifications::class,
            fn (SendQueuedNotifications $job): bool => $job->notification instanceof ResetPassword,
        );
        Mail::assertNothingSent();
    }

    public function test_a_refused_mail_message_does_not_change_the_answer(): void
    {
        config([
            'queue.default' => 'database',
            // A relay on a closed port: handing the message over fails.
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => 'localhost',
            'mail.mailers.smtp.port' => 1,
            'mail.mailers.smtp.timeout' => 1,
        ]);
        User::factory()->create(['email' => 'user@example.com']);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:276
        $known = $this->postJson('/api/forgot-password', ['email' => 'user@example.com'])->assertOk();
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:276
        $unknown = $this->postJson('/api/forgot-password', ['email' => 'nobody@example.com'])->assertOk();

        $this->assertSame($known->json(), $unknown->json());
        // Only the known address queued work, and no mail left the request.
        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseCount('failed_jobs', 0);

        // The worker takes the job after the visitor had the answer; its mailer
        // refuses the message, and the mail job's own retries outlast the worker's single try.
        $this->artisan('queue:work', [
            'connection' => 'database',
            '--queue' => 'default',
            '--once' => true,
            '--tries' => 1,
        ])->assertSuccessful();

        $this->assertDatabaseCount('failed_jobs', 0);
        $job = DB::table('jobs')->sole();
        $this->assertSame(1, (int) $job->attempts);
        $this->assertNull($job->reserved_at);
        $this->assertGreaterThan(now()->getTimestamp(), (int) $job->available_at);
    }

    /**
     * A panel with no way to send mail (no email provider, no
     * Engine relay: the `log` mailer) must not answer that a link was sent.
     * It says why, the same for every address, and stores no token.
     */
    public function test_forgot_password_says_so_when_the_panel_cannot_send_mail(): void
    {
        Notification::fake();
        config(['mail.default' => 'log', 'mail.mailers.relay.host' => '']);
        $user = User::factory()->create(['email' => 'user@example.com']);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:276
        $known = $this->postJson('/api/forgot-password', ['email' => 'user@example.com'])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/auth/LoginView.vue:456 (`error.response.data.errors.email[0]`)
            ->assertJsonPath('errors.email.0', ForgotPasswordController::NO_MAIL_MESSAGE);
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:276
        $unknown = $this->postJson('/api/forgot-password', ['email' => 'nobody@example.com'])->assertStatus(422);

        // Still nothing about which addresses have an account.
        $this->assertSame($known->json(), $unknown->json());
        Notification::assertNotSentTo($user, ResetPassword::class);
        $this->assertDatabaseCount('password_reset_tokens', 0);
    }

    public function test_forgot_password_sends_through_the_engine_relay(): void
    {
        Notification::fake();
        // The host's mailer is `log`, but the Engine handed its relay: mail can leave.
        config(['mail.default' => 'relay', 'mail.mailers.relay.host' => 'relay.example.com']);
        $user = User::factory()->create(['email' => 'user@example.com']);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:276
        $this->postJson('/api/forgot-password', ['email' => 'user@example.com'])
            ->assertOk()
            // CA reads: src/frontend/client-area/src/shared/ui/language/LanguageSwitcher.vue:188 (`response.data.message`)
            ->assertJsonPath('message', 'If an account exists for that e-mail address, we have sent it a link to reset the password.');

        Notification::assertSentTo($user, ResetPassword::class);
    }

    public function test_reset_password_changes_the_password(): void
    {
        $user = User::factory()->create([
            'email' => 'user@example.com',
            'password' => 'old-password',
        ]);

        // The broker stores a hash; createToken returns the plaintext for the link.
        $token = Password::broker()->createToken($user);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:295
        // CA reads: src/frontend/client-area/src/shared/ui/language/LanguageSwitcher.vue:188 (`response.data.message`)
        $this->postJson('/api/reset-password', [
            'token' => $token,
            'email' => 'user@example.com',
            'password' => 'New-Password1!',
            'password_confirmation' => 'New-Password1!',
        ])
            ->assertOk()
            ->assertJsonPath('message', 'Your password has been reset.');

        $this->assertTrue(Hash::check('New-Password1!', $user->fresh()->password));
    }

    public function test_reset_password_while_logged_in_answers_json_without_a_redirect(): void
    {
        $user = User::factory()->create(['email' => 'user@example.com', 'password' => 'old-password']);
        $token = Password::broker()->createToken($user);

        // A `guest` 302 would reach the Client Area as the SPA page (a 200), which it reads as a reset.
        $this->actingAs($user)
// CA: src/frontend/client-area/src/shared/session/session.api.ts:295
            ->postJson('/api/reset-password', [
                'token' => $token,
                'email' => 'user@example.com',
                'password' => 'New-Password1!',
                'password_confirmation' => 'New-Password1!',
            ])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/shared/session/session.api.ts:295 (the alert shows `errors.email[0]` and stays on the form)
            ->assertJsonPath('errors.email.0', NewPasswordController::SIGNED_IN_MESSAGE);

        $this->assertTrue(Hash::check('old-password', $user->fresh()->password));
        $this->assertTrue(Password::broker()->tokenExists($user->fresh(), $token));
    }

    public function test_reset_password_clears_the_generated_password_flag(): void
    {
        $user = User::factory()->create([
            'email' => 'user@example.com',
            'password_generated' => true,
        ]);
        $token = Password::broker()->createToken($user);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:295
        $this->postJson('/api/reset-password', [
            'token' => $token,
            'email' => 'user@example.com',
            'password' => 'New-Password1!',
            'password_confirmation' => 'New-Password1!',
        ])->assertOk();

        $this->assertFalse($user->fresh()->password_generated);
    }

    public function test_reset_password_answers_a_known_and_an_unknown_email_the_same(): void
    {
        $user = User::factory()->create([
            'email' => 'user@example.com',
            'password' => 'old-password',
        ]);
        $attempt = [
            'token' => 'not-a-real-token',
            'password' => 'New-Password1!',
            'password_confirmation' => 'New-Password1!',
        ];

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:295
        $known = $this->postJson('/api/reset-password', ['email' => 'user@example.com'] + $attempt);
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:295
        $unknown = $this->postJson('/api/reset-password', ['email' => 'nobody@example.com'] + $attempt);

        $known->assertStatus(422);
        $unknown->assertStatus(422);
        $this->assertSame($known->json(), $unknown->json());
        // CA reads: src/frontend/client-area/src/views/auth/LoginView.vue:456 (`response.data.errors.email[0]`)
        $known->assertJsonPath('errors.email.0', PasswordResetRefusedResponse::MESSAGE);
        $this->assertTrue(Hash::check('old-password', $user->fresh()->password));
    }

    public function test_a_refused_reset_answers_json_without_an_accept_header(): void
    {
        User::factory()->create(['email' => 'user@example.com']);

        // An API client's XHR without Accept.
        $response = $this->withHeader('X-Requested-With', 'XMLHttpRequest')
            // CA: src/frontend/client-area/src/shared/session/session.api.ts:295
            ->post('/api/reset-password', [
                'token' => 'not-a-real-token',
                'email' => 'user@example.com',
                'password' => 'New-Password1!',
                'password_confirmation' => 'New-Password1!',
            ]);

        $response->assertStatus(422);
        $response->assertHeader('Content-Type', 'application/json');
        // CA reads: src/frontend/client-area/src/shared/ui/language/LanguageSwitcher.vue:188 (`response.data.message`)
        $response->assertJsonPath('message', PasswordResetRefusedResponse::MESSAGE);
        // CA reads: src/frontend/client-area/src/views/auth/LoginView.vue:456 (`response.data.errors.email[0]`)
        $response->assertJsonPath('errors.email.0', PasswordResetRefusedResponse::MESSAGE);
    }

    public function test_a_refused_reset_answers_the_same_json_to_every_accept(): void
    {
        User::factory()->create(['email' => 'user@example.com']);
        $attempt = [
            'token' => 'not-a-real-token',
            'email' => 'user@example.com',
            'password' => 'New-Password1!',
            'password_confirmation' => 'New-Password1!',
        ];

        $bodies = [];
        foreach (['*/*', 'text/html', 'application/json'] as $accept) {
            // CA: src/frontend/client-area/src/shared/session/session.api.ts:295
            $response = $this->withHeaders([
                'X-Requested-With' => 'XMLHttpRequest',
                'Accept' => $accept,
            ])->post('/api/reset-password', $attempt);

            $response->assertStatus(422);
            $response->assertHeader('Content-Type', 'application/json');
            $bodies[$accept] = $response->json();
            // CA reads: src/frontend/client-area/src/views/auth/LoginView.vue:456 (`response.data.errors.email[0]`)
            $response->assertJsonPath('errors.email.0', PasswordResetRefusedResponse::MESSAGE);
        }

        $this->assertSame($bodies['application/json'], $bodies['*/*']);
        $this->assertSame($bodies['application/json'], $bodies['text/html']);
    }

    public function test_reset_password_refuses_the_current_password_and_keeps_the_link(): void
    {
        $user = User::factory()->create(['email' => 'user@example.com', 'password' => 'Old-Password1!']);
        $token = Password::broker()->createToken($user);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:295
        // CA reads: src/frontend/client-area/src/views/auth/LoginView.vue:456 (the error alert; the 2.X CA falls back to `errors.password[0]`)
        $this->postJson('/api/reset-password', [
            'token' => $token,
            'email' => 'user@example.com',
            'password' => 'Old-Password1!',
            'password_confirmation' => 'Old-Password1!',
        ])
            ->assertStatus(422)
            ->assertJsonPath('errors.password.0', UpdateUserPassword::SAME_AS_CURRENT);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:295
        $this->postJson('/api/reset-password', [
            'token' => $token,
            'email' => 'user@example.com',
            'password' => 'New-Password1!',
            'password_confirmation' => 'New-Password1!',
        ])->assertOk();

        $this->assertTrue(Hash::check('New-Password1!', $user->fresh()->password));
    }

    public function test_a_link_spent_by_a_parallel_request_writes_nothing(): void
    {
        $user = User::factory()->create(['email' => 'user@example.com', 'password' => 'Old-Password1!']);
        $token = Password::broker()->createToken($user);

        // Two parallel POST /reset-password with one link both pass the broker's
        // token check before either deletes the row. The first one's action
        // spends the link; the second runs the action with the same input.
        $action = app(ResetsUserPasswords::class);
        $action->reset($user, ['token' => $token, 'password' => 'First-Password1!', 'password_confirmation' => 'First-Password1!']);

        try {
            $action->reset($user->fresh(), ['token' => $token, 'password' => 'Second-Password1!', 'password_confirmation' => 'Second-Password1!']);
            $this->fail('The second request with a spent link was accepted.');
        } catch (ValidationException $e) {
            $this->assertSame([PasswordResetRefusedResponse::MESSAGE], $e->errors()['email'] ?? null);
        }

        $this->assertTrue(Hash::check('First-Password1!', $user->fresh()->password));

        // The link stays dead over HTTP too.
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:295
        // CA reads: src/frontend/client-area/src/views/auth/LoginView.vue:456 (`response.data.errors.email[0]`)
        $this->postJson('/api/reset-password', [
            'token' => $token,
            'email' => 'user@example.com',
            'password' => 'Third-Password1!',
            'password_confirmation' => 'Third-Password1!',
        ])
            ->assertStatus(422)
            ->assertJsonPath('errors.email.0', PasswordResetRefusedResponse::MESSAGE);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function wrongTypedResetFields(): array
    {
        return [
            'token as an array' => [['token' => ['x']], 'token'],
            'token as an object' => [['token' => ['a' => 'b']], 'token'],
            'email as an array' => [['email' => ['user@example.com']], 'email'],
            'password as an array' => [['password' => ['New-Password1!'], 'password_confirmation' => ['New-Password1!']], 'password'],
        ];
    }

    /**
     * A wrong-typed field on the unauthenticated reset is a 422 on that field,
     * also while the e-mail has a pending reset; the pending reset is kept.
     *
     * @param  array<string, mixed>  $override
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('wrongTypedResetFields')]
    public function test_a_wrong_typed_reset_field_is_a_422_on_the_field(array $override, string $field): void
    {
        $user = User::factory()->create(['email' => 'user@example.com', 'password' => Hash::make('Old-Password1!')]);
        // A pending reset (any anonymous forgot-password makes one).
        $token = Password::broker()->createToken($user);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:295
        // CA reads: src/frontend/client-area/src/views/auth/LoginView.vue:456 (`response.data.message`)
        $this->postJson('/api/reset-password', array_merge([
            'token' => $token,
            'email' => 'user@example.com',
            'password' => 'New-Password1!',
            'password_confirmation' => 'New-Password1!',
        ], $override))
            ->assertStatus(422)
            ->assertJsonValidationErrors([$field]);

        $this->assertTrue(Hash::check('Old-Password1!', $user->fresh()->password));
        $this->assertDatabaseHas('password_reset_tokens', ['email' => 'user@example.com']);
    }
}
