<?php

namespace PanelAlpha\ClientArea\Support;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use PanelAlpha\ClientArea\Http\Requests\UserApi\UserApiTokenStoreRequest;

/**
 * A name a person can read: it draws at least one character, and holds no
 * text-direction control, which reorders the text around it (the heading, the
 * browser tab). Joiners and marks inside a name stay: Persian and Indic names
 * are written with them.
 *
 * The strict form is for a name that tells one key, client or plan from
 * another: it also refuses every character that hides inside a name.
 */
final class VisibleName implements ValidationRule
{
    public const string BLANK = 'The :attribute must contain at least one visible character.';

    public const string DIRECTION = 'The :attribute cannot contain text-direction control characters.';

    public const string HIDDEN = 'The :attribute cannot contain control, text-direction or invisible characters.';

    /** Everything that draws nothing by itself: control and format characters, marks, spaces and the blank fillers. */
    private const string DRAWS_NOTHING = '/[\p{Cc}\p{Cf}\p{M}\p{Z}\x{115F}\x{1160}\x{2800}\x{3164}\x{FFA0}]+/u';

    /** The embedding, override and isolate controls. */
    private const string TEXT_DIRECTION = '/[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

    public function __construct(private readonly bool $strict = false, private readonly ?string $stored = null) {}

    /**
     * @param  string|null  $stored  the name the record already has: sent back unchanged it passes, so the rest of
     *                               the record can be saved
     */
    public static function strict(?string $stored = null): self
    {
        return new self(true, $stored);
    }

    /**
     * @param  Closure(string): mixed  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || $value === '' || $value === $this->stored) {
            return;
        }
        $refusal = self::refusal($value, $this->strict);
        if ($refusal !== null) {
            $fail($refusal);
        }
    }

    public static function accepts(string $name): bool
    {
        return $name !== '' && self::refusal($name) === null;
    }

    public static function acceptsStrictly(string $name): bool
    {
        return $name !== '' && self::refusal($name, true) === null;
    }

    /**
     * A name another service gives (a social sign-in, a Stripe checkout, the
     * Hub) without what the strict form refuses, and `''` when nothing of it
     * shows: nobody is there to correct it, and the account must still be made.
     */
    public static function cleaned(string $name): string
    {
        $shown = trim(preg_replace(UserApiTokenStoreRequest::UNSHOWABLE, '', $name) ?? $name);

        return self::acceptsStrictly($shown) ? $shown : '';
    }

    private static function refusal(string $name, bool $strict = false): ?string
    {
        if (preg_replace(self::DRAWS_NOTHING, '', $name) === '') {
            return self::BLANK;
        }
        if ($strict) {
            return preg_match(UserApiTokenStoreRequest::UNSHOWABLE, $name) === 1 ? self::HIDDEN : null;
        }

        return preg_match(self::TEXT_DIRECTION, $name) === 1 ? self::DIRECTION : null;
    }
}
