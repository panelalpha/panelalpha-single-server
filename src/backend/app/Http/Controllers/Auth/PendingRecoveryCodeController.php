<?php

namespace App\Http\Controllers\Auth;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Collection;
use Laravel\Fortify\Events\RecoveryCodesGenerated;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\RecoveryCode;

/**
 * The new backup codes shown after a backup-code sign-in. They are kept in
 * the session and replace the user's codes only when the user confirms they
 * saved them: a sign-in left before that keeps the printed codes valid.
 */
final class PendingRecoveryCodeController extends Controller
{
    private const string SESSION_KEY = 'auth.pending_recovery_codes';

    public const string NOTHING_PENDING = 'There are no new backup codes to save. Sign in again to get them.';

    /** GET /api/user/two-factor-recovery-codes/pending – the same set until it is saved. */
    public function show(Request $request): JsonResponse
    {
        $user = $request->user() ?? abort(401);
        if ($user->two_factor_secret === null) {
            abort(404);
        }

        $codes = $request->session()->get(self::SESSION_KEY);
        if (! is_array($codes) || $codes === []) {
            $codes = Collection::times(8, static fn (): string => RecoveryCode::generate())->all();
            $request->session()->put(self::SESSION_KEY, $codes);
        }

        return response()->json(array_values($codes));
    }

    /** POST /api/user/two-factor-recovery-codes/pending – the shown set replaces the codes in use. */
    public function store(Request $request): Response|JsonResponse
    {
        $user = $request->user() ?? abort(401);
        $codes = $request->session()->pull(self::SESSION_KEY);
        if ($user->two_factor_secret === null || ! is_array($codes) || $codes === []) {
            return response()->json(['message' => self::NOTHING_PENDING], 422);
        }

        $user->forceFill([
            'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt((string) json_encode(array_values($codes))),
        ])->save();

        RecoveryCodesGenerated::dispatch($user);

        return response()->noContent();
    }
}
