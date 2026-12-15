<?php

namespace PanelAlpha\Community\Http\Controllers;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Validator;
use PanelAlpha\ClientArea\Contracts\FirstUserCreator;
use PanelAlpha\ClientArea\Contracts\SetupState;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\Community\Http\Requests\SetupRequest;
use PanelAlpha\Community\Setup\FirstRunSetup;
use PanelAlpha\Community\Setup\SetupAlreadyDone;

/**
 * The guest endpoint that creates the panel's only user and its server name,
 * then logs that user in.
 */
class SetupController extends Controller
{
    public function store(
        Request $request,
        SetupState $state,
        FirstUserCreator $creator,
        FirstRunSetup $setup,
    ): JsonResponse {
        // Before the lock: no user may be created that the browser cannot be
        // logged in as.
        if (! $request->hasSession()) {
            return $this->noSession($request);
        }

        // The variables were delivered and could not create the account: the
        // operator repairs it, no visitor may take the panel. Before the
        // required() gate, which is false while this holds.
        if ($state->blocked()) {
            return $this->firstUserFailed();
        }

        // Cheap early answer; the authoritative check is repeated under the lock.
        if (! $state->required()) {
            return $this->alreadyDone();
        }

        // After the gates above, so an invalid body cannot mask a 404, 400 or 409.
        Validator::make($request->all(), (new SetupRequest)->rules())->validate();

        try {
            $setup->run(function () use ($request, $creator): Authenticatable {
                $name = $request->string('name')->trim()->toString();

                return $creator->create(
                    $request->string('email')->toString(),
                    $request->string('password')->toString(),
                    $name === '' ? null : $name,
                );
            }, $request->string('server_name')->toString());
        } catch (SetupAlreadyDone) {
            return $this->alreadyDone();
        }

        return response()->json([], 201);
    }

    /**
     * No session on this address. Sessions are kept for APP_URL, the saved URL and
     * the address the `Origin`/`Referer` names (AddPanelUrlToStatefulDomains), and
     * RefuseForeignOrigin refuses writes from other pages, so the usual cause is a
     * request that names no page at all (a script, or a proxy dropping headers).
     */
    private function noSession(Request $request): JsonResponse
    {
        $configured = rtrim(Payload::string(config('app.url')), '/');
        $opened = $request->getSchemeAndHttpHost();
        $from = $this->browserOrigin($request);
        $panel = $configured !== '' ? $configured : $opened;

        $message = $from === null
            ? 'The request did not say which page sent it (no Origin or Referer header), so the panel cannot start a login session for it.'
                ." Finish the setup in a browser at {$panel}."
            : "The panel could not start a login session for the page at {$from} (the request reached the panel as {$opened})."
                ." Open the panel at {$panel} and try again.";

        return response()->json([
            'message' => $message,
            'app_url' => $configured,
            'opened_at' => $opened,
            'origin' => $from,
        ], 400);
    }

    /**
     * `scheme://host[:port]` of the page the browser says it sent the request
     * from (`Origin`, else `Referer`), or null when it names none.
     */
    private function browserOrigin(Request $request): ?string
    {
        $from = $request->headers->get('origin');
        if ($from === null || $from === '' || $from === 'null') {
            $from = $request->headers->get('referer');
        }
        if ($from === null || $from === '') {
            return null;
        }

        $scheme = parse_url($from, PHP_URL_SCHEME);
        $host = parse_url($from, PHP_URL_HOST);
        if (! is_string($scheme) || ! is_string($host) || $host === '') {
            return null;
        }
        $port = parse_url($from, PHP_URL_PORT);

        return $scheme.'://'.$host.(is_int($port) ? ':'.$port : '');
    }

    private function alreadyDone(): JsonResponse
    {
        return response()->json(['message' => 'The setup is already done.'], 409);
    }

    private function firstUserFailed(): JsonResponse
    {
        return response()->json([
            'message' => 'The first account could not be created from PANELALPHA_USER_EMAIL and PANELALPHA_USER_PASSWORD. '
                .'Fix them and restart the panel, or run `php artisan users:create` on the server.',
        ], 409);
    }
}
