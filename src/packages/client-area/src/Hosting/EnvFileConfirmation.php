<?php

namespace PanelAlpha\ClientArea\Hosting;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Contracts\GeneratedPasswords;
use PanelAlpha\ClientArea\Contracts\TwoFactorCodes;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\ClientAreaRouteCall;

/**
 * The confirmation in front of an env value in the browser: the account's
 * password, or its authenticator code with two-factor authentication on. An
 * account with a generated password and no second factor has nothing to
 * confirm with and is not asked ({@see required()}). It holds for
 * {@see WINDOW} seconds, so one confirmation covers a reveal and the edit
 * that follows it.
 *
 * Only a browser session is asked; a REST key's access is its own permission.
 * An MCP key usually sits in an AI assistant's configuration, so it gets the
 * values masked and cannot change them ({@see mcp()}).
 */
final class EnvFileConfirmation
{
    public const int WINDOW = 300;

    public const string FIELD_PASSWORD = 'password';

    public const string FIELD_CODE = 'code';

    public const string SESSION_KEY = 'client-area.env_file.confirmed_at';

    public function __construct(
        private readonly TwoFactorCodes $codes,
        private readonly GeneratedPasswords $generated,
    ) {}

    /**
     * Whether the request comes from a signed-in browser, the one caller that
     * gets masked values and has to confirm.
     */
    public static function interactive(Request $request): bool
    {
        return $request->hasSession() && $request->attributes->get(ClientAreaRouteCall::ATTRIBUTE) !== true;
    }

    /**
     * Whether the request is a Client Area route called from `<panel>/mcp`
     * ({@see ClientAreaRouteCall}), which reads env values masked only.
     */
    public static function mcp(Request $request): bool
    {
        return $request->attributes->get(ClientAreaRouteCall::ATTRIBUTE) === true;
    }

    public function confirmed(Request $request): bool
    {
        if (! self::interactive($request)) {
            return true;
        }
        $at = Payload::int($request->session()->get(self::SESSION_KEY));

        return $at !== null && now()->unix() - $at < self::WINDOW;
    }

    /**
     * Whether the account has to confirm at all. A generated password the user
     * never saw, with no second factor, leaves nothing to confirm with.
     */
    public function required(Authenticatable $account): bool
    {
        return $this->codes->enabled($account) || ! $this->generated->generated($account);
    }

    /**
     * What the account confirms with: `code` with two-factor authentication on,
     * `password` otherwise.
     */
    public function method(Authenticatable $account): string
    {
        return $this->codes->enabled($account) ? self::FIELD_CODE : self::FIELD_PASSWORD;
    }

    /**
     * @throws ValidationException
     */
    public function confirm(Request $request, Authenticatable $account): void
    {
        if (! $this->required($account)) {
            // No mark in the session: a user who turns two-factor on later must give the code.
            return;
        }
        $field = $this->method($account);
        $given = Payload::string($request->input($field));
        if ($given === '') {
            throw ValidationException::withMessages([$field => [Payload::string(__('client-area::env_file.confirm_'.$field.'_required'))]]);
        }

        $valid = $field === self::FIELD_CODE
            ? $this->codes->valid($account, trim($given))
            : Hash::check($given, Payload::string($account->getAuthPassword()));
        if (! $valid) {
            throw ValidationException::withMessages([$field => [Payload::string(__('client-area::env_file.confirm_'.$field.'_invalid'))]]);
        }

        if ($request->hasSession()) {
            $request->session()->put(self::SESSION_KEY, now()->unix());
        }
    }
}
