<?php

namespace Tests\Feature\Auth;

use Tests\TestCase;

/**
 * The line under the reset form leads back to the sign-in for someone who
 * remembered the password.
 */
class ForgotPasswordPageTextTest extends TestCase
{
    public function test_the_line_under_the_reset_form_reads_as_a_sentence(): void
    {
        // CA: src/frontend/client-area/src/app/i18n.ts:59
        $bundle = $this->getJson('/api/en/translation.json')
            ->assertOk()
            ->json();

        // CA reads: src/frontend/client-area/src/views/auth/ForgotPasswordView.vue:37 (`message.falseAlert` before the Sign In link)
        $this->assertSame('Remembered your password?', $bundle['message']['falseAlert'] ?? null);
    }
}
