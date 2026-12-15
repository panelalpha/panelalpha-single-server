<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Services\Auth\UserGeneratedPasswords;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Auth\User as OtherAccount;
use PanelAlpha\ClientArea\Contracts\GeneratedPasswords;
use Tests\TestCase;

/**
 * Contract: the host answers {@see GeneratedPasswords} from `users.password_generated`
 * (set by `CreateUser::createWithGeneratedPassword()`); the controller's default
 * is `false`. The env file gate reads it (see EnvFileHiddenValuesTest).
 */
class UserGeneratedPasswordsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_host_binds_its_own_answer(): void
    {
        $this->assertInstanceOf(UserGeneratedPasswords::class, app(GeneratedPasswords::class));
    }

    public function test_a_generated_password_is_reported_only_while_the_flag_is_set(): void
    {
        $user = User::factory()->create();
        $generated = app(GeneratedPasswords::class);

        $this->assertFalse($generated->generated($user));

        $user->forceFill(['password_generated' => true])->save();
        $this->assertTrue($generated->generated($user));

        $user->forceFill(['password_generated' => false])->save();
        $this->assertFalse($generated->generated($user));
    }

    public function test_another_account_type_is_never_generated(): void
    {
        $this->assertFalse(app(GeneratedPasswords::class)->generated(new OtherAccount));
    }
}
