<?php

namespace PanelAlpha\ClientArea\Http\Middleware;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use PanelAlpha\ClientArea\Hosting\EnvFileConfirmation;
use PanelAlpha\ClientArea\Support\Payload;
use Symfony\Component\HttpFoundation\Response;

/**
 * A browser request that reads or writes env values needs a recent
 * confirmation ({@see EnvFileConfirmation}). Without one it answers 423 with
 * what the account confirms with, and the Client Area asks for it and sends
 * the request again. An account that has nothing to confirm with (a generated
 * password and two-factor authentication off) passes.
 */
final class EnsureEnvFileConfirmed
{
    public const string ALIAS = 'env-file.confirmed';

    public function __construct(private readonly EnvFileConfirmation $confirmation) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        return $this->refusal($request) ?? $next($request);
    }

    /**
     * The 423 a request without the confirmation gets, or null when it may go on.
     */
    public function refusal(Request $request): ?JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof Authenticatable || ! $this->confirmation->required($user) || $this->confirmation->confirmed($request)) {
            return null;
        }

        return response()->json([
            'message' => Payload::string(__('client-area::env_file.confirm_required')),
            'confirm' => $this->confirmation->method($user),
        ], 423);
    }
}
