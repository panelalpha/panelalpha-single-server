<?php

namespace PanelAlpha\ClientArea\Http\Requests\WordPress;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

/**
 * POST /projects/{application}/wordpress/users – the old
 * `Requests/User/Instance/Wordpress/UserStoreRequest` rules.
 */
final class WordPressUserRequest extends FormRequest
{
    /** The roles a WordPress user may be given here. */
    public const string ROLES = 'administrator,editor,author,contributor,subscriber';

    /**
     * The `wp_users` column widths (WordPress schema.php: user_login
     * varchar(60), user_email varchar(100), display_name varchar(250)). A
     * longer value would not be stored.
     */
    public const int USERNAME_MAX = 60;

    public const int EMAIL_MAX = 100;

    public const int DISPLAY_NAME_MAX = 250;

    public const string DISPLAY_NAME_NO_TEXT = 'The display name must contain text: WordPress removes HTML tags from it, so nothing would be left.';

    /**
     * WordPress drops the tags of a display name (`sanitize_user_field()`), so
     * it needs some text besides its tags, as `required` means.
     * A `<script>` or `<style>` element counts as tags with its contents, as
     * in WordPress's `wp_strip_all_tags()`: `strip_tags()` alone keeps
     * `alert(1)` of `<script>alert(1)</script>`.
     */
    public static function displayNameText(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && trim(strip_tags((string) preg_replace('@<(script|style)[^>]*?>.*?</\\1>@si', '', $value))) === '') {
                $fail(self::DISPLAY_NAME_NO_TEXT);
            }
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'username' => ['required', 'string', 'max:'.self::USERNAME_MAX],
            'email' => ['required', 'email', 'max:'.self::EMAIL_MAX],
            'display_name' => ['required', 'string', 'max:'.self::DISPLAY_NAME_MAX, self::displayNameText()],
            'password' => ['required', 'string', Password::defaults()],
            'role' => ['required', 'in:'.self::ROLES],
            'send_email' => ['boolean', 'nullable'],
        ];
    }
}
