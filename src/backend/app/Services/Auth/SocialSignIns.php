<?php

namespace App\Services\Auth;

use Illuminate\Http\Request;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * The provider sign-ins this browser started and has not finished, by their
 * OAuth `state`. Socialite keeps one `state` per session, so a sign-in opened
 * in a second tab would make the callbacks of both fail.
 */
final class SocialSignIns
{
    /** Host-only session key; no package reads it. */
    private const string SESSION_KEY = 'social_sign_ins';

    /** Socialite's own session key for the `state` its callback check pulls. */
    private const string SOCIALITE_STATE = 'state';

    /** The oldest is dropped: a page left open must not grow the session. */
    private const int MAX_OPEN = 10;

    /**
     * Keep the sign-in Socialite just made a `state` for.
     */
    public static function started(Request $request, string $provider, ?int $signUpPlan): void
    {
        $state = $request->hasSession() ? Payload::nullableString($request->session()->get(self::SOCIALITE_STATE)) : null;
        if ($state === null) {
            return;
        }

        $open = self::open($request);
        $open[$state] = ['provider' => $provider, 'plan_id' => $signUpPlan];
        $request->session()->put(self::SESSION_KEY, array_slice($open, -self::MAX_OPEN, null, true));
    }

    /**
     * Hand the callback's own `state` to Socialite's check and use it up. A
     * `state` this browser was not given leaves the open sign-ins as they are.
     *
     * @return array{plan_id: int|null}|null null for a `state` that is not an open sign-in with this provider
     */
    public static function finish(Request $request, string $provider): ?array
    {
        if (! $request->hasSession()) {
            return null;
        }

        $state = Payload::nullableString($request->input('state')) ?? '';
        $open = self::open($request);
        $signIn = Payload::object($open[$state] ?? null);
        if (($signIn['provider'] ?? null) !== $provider) {
            return null;
        }

        unset($open[$state]);
        $request->session()->put(self::SESSION_KEY, $open);
        $request->session()->put(self::SOCIALITE_STATE, $state);

        return ['plan_id' => Payload::int($signIn['plan_id'] ?? null)];
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function open(Request $request): array
    {
        $open = $request->session()->get(self::SESSION_KEY);

        return is_array($open) ? $open : [];
    }
}
