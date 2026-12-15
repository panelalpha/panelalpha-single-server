<?php

namespace PanelAlpha\Community\Http\Controllers;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PanelAlpha\ClientArea\Contracts\FirstUserCreator;
use PanelAlpha\ClientArea\Contracts\PanelUrl;
use PanelAlpha\ClientArea\Contracts\SetupState;
use PanelAlpha\Hub\HubClient;
use PanelAlpha\Hub\HubConnectedUser;
use PanelAlpha\Hub\HubDisconnection;
use PanelAlpha\Hub\HubPairing;
use PanelAlpha\Community\Http\Controllers\Concerns\AnswersHubCalls;
use PanelAlpha\Community\Hub\HubActivation;
use PanelAlpha\Community\Hub\PairingRejected;
use PanelAlpha\Community\Hub\PendingHubConnect;
use PanelAlpha\Community\Hub\Sleeper;
use PanelAlpha\Community\Http\Requests\SetupRequest;
use PanelAlpha\Community\Setup\FirstRunSetup;
use PanelAlpha\Community\Setup\SetupAlreadyDone;
use PanelAlpha\EngineClient\Support\Payload;
use Throwable;

/**
 * Connect the panel to PanelAlpha Hub from the setup wizard or Settings, and
 * disconnect it from Settings.
 *
 * device_code and a random state are kept in the visitor's own session; only a
 * return to /hub-connected with that state activates the pairing. While the
 * setup is required, the approval also creates the admin from the approving Hub
 * user (`user`, contract 1.4), in one transaction with the pairing and the
 * first report. The pairing keeps that Hub user's id, the only `sub` a login
 * ticket may name, so an approval without a `user` pairs nothing. device_code
 * is never sent to the browser or logged.
 */
class HubConnectController extends Controller
{
    use AnswersHubCalls;

    private const string DENIED = 'Not connected. The request was denied on PanelAlpha Hub.';

    private const string LINK_EXPIRED = 'The link expired. Start again.';

    private const string ALREADY_DONE = 'The setup is already done.';

    private const int RETURN_POLL_SECONDS = 10;

    public function __construct(
        private readonly HubClient $hub,
        private readonly HubPairing $pairing,
        private readonly Container $container,
        private readonly Sleeper $sleeper,
        private readonly SetupState $setupState,
        private readonly FirstRunSetup $setup,
        private readonly FirstUserCreator $users,
        private readonly HubActivation $activation,
    ) {}

    public function status(): JsonResponse
    {
        return new JsonResponse($this->pairing->summary());
    }

    public function start(Request $request): JsonResponse
    {
        if (! $request->hasSession()) {
            return $this->error('Connecting needs a signed-in browser session. Reload the page and try again.', 409);
        }
        $setupRequired = $this->setupState->required();
        $request->validate(['admin_url' => ['nullable', 'string', 'max:2048']]
            + ($setupRequired ? ['server_name' => (new SetupRequest)->rules()['server_name']] : []));
        // A new request replaces a pending one: close it on the Hub, or an approval there is left behind.
        $previous = PendingHubConnect::of($request);
        PendingHubConnect::forget($request);
        if ($previous !== null && $previous->deviceCode !== '') {
            $this->cancelOnHub($previous->deviceCode);
        }

        // The Hub returns the browser to admin_url, so use the address the user is on.
        // A guest is unauthenticated and could send the approver's browser to a foreign
        // origin: for them it is always the panel's own address.
        $adminUrl = $request->user() === null ? '' : HubClient::origin($request->string('admin_url')->toString());
        if (! preg_match('#^https?://#', $adminUrl)) {
            $adminUrl = HubClient::origin($this->container->make(PanelUrl::class)->base());
        }

        try {
            $response = $this->hub->createConnectRequest($adminUrl);
        } catch (Throwable $e) {
            // The class only: a transport message may carry the request URL.
            Log::warning('PanelAlpha Hub connect request failed', ['exception' => $e::class]);

            return $this->error(self::HUB_UNREACHABLE, 502);
        }

        if ($response->status() !== 201) {
            return $this->hubRefusal($response, $response->json('error') === 'invalid_address'
                ? 'PanelAlpha needs a public IP address and an https:// URL for this panel.'
                : null);
        }

        $expiresIn = min(max(Payload::int($response->json('expires_in')) ?? 900, 60), 1800);
        $deviceCode = Payload::string($response->json('device_code'));
        $link = Payload::string($response->json('link'));
        if (! HubClient::isHubUrl($link)) {
            // Nothing is kept for a request the browser cannot follow, so close it on the Hub.
            if ($deviceCode !== '') {
                $this->cancelOnHub($deviceCode);
            }

            return $this->error(self::HUB_UNEXPECTED_ADDRESS, 502);
        }

        $state = Str::random(32);
        (new PendingHubConnect(
            $deviceCode,
            $state,
            $adminUrl,
            $setupRequired ? $request->string('server_name')->toString() : null,
            now()->getTimestamp() + $expiresIn,
        ))->keep($request);

        $link .= (str_contains($link, '?') ? '&' : '?').'state='.$state;

        return new JsonResponse([
            'user_code' => Payload::string($response->json('user_code')),
            'link' => $link,
            'expires_in' => $expiresIn,
        ]);
    }

    /**
     * The browser came back from the Hub: /hub-connected?state=...&result=approved|denied
     */
    public function complete(Request $request): JsonResponse
    {
        $request->validate([
            'state' => ['required', 'string', 'max:128'],
            'result' => ['nullable', 'string', 'max:32'],
        ]);
        $pending = PendingHubConnect::of($request);
        $state = $request->string('state')->toString();

        if ($pending === null || ! hash_equals($pending->state, $state)) {
            return $this->error('This connection was not started here.', 422);
        }
        if ($pending->expired()) {
            PendingHubConnect::forget($request);

            return $this->result('expired', self::LINK_EXPIRED);
        }
        if ($request->string('result')->toString() !== 'approved') {
            PendingHubConnect::forget($request);
            $this->cancelOnHub($pending->deviceCode);

            return $this->result('denied', self::DENIED);
        }

        // One poll loop per session: a second tab or a double click must not poll in parallel.
        $lock = Cache::lock('community:hub-complete:'.sha1($request->session()->getId()), self::RETURN_POLL_SECONDS + 20);
        if (! $lock->get()) {
            // `code` tells this 409 from "the setup is already done": the wizard keeps the state and waits.
            return new JsonResponse(['message' => 'The connection is already being confirmed. Wait a moment.', 'code' => 'confirming'], 409);
        }

        try {
            return $this->poll($request, $pending);
        } finally {
            $lock->release();
        }
    }

    /**
     * The pending record is kept until the Hub gives a final answer, so a Hub
     * hiccup or a timeout can be retried with the same state.
     */
    private function poll(Request $request, PendingHubConnect $pending): JsonResponse
    {
        $deadline = microtime(true) + (float) self::RETURN_POLL_SECONDS;
        do {
            try {
                // A poll never runs past the deadline by more than the 1 s floor.
                $response = $this->hub->pollConnectRequest($pending->deviceCode, $deadline - microtime(true));
            } catch (Throwable $e) {
                Log::warning('PanelAlpha Hub poll failed', ['exception' => $e::class]);
                $response = null;
            }

            if ($response && $response->status() === 200) {
                PendingHubConnect::forget($request);

                return $this->activate($request, Payload::object($response->json()), $pending);
            }

            $error = $response === null ? '' : Payload::string($response->json('error'));
            if ($error === 'access_denied') {
                PendingHubConnect::forget($request);

                return $this->result('denied', self::DENIED);
            }
            // A definite 4xx answer from the Hub (expired_token, unknown code) is final;
            // pending, slow_down, 429, 5xx and transport errors are retried until the deadline.
            if ($response && $this->isFinalError($response->status(), $error)) {
                PendingHubConnect::forget($request);

                return $this->result('expired', self::LINK_EXPIRED);
            }

            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                break;
            }
            $this->sleeper->sleep(min($error === 'slow_down' ? 3.0 : 1.0, $remaining));
        } while (microtime(true) < $deadline);

        return $this->result('pending', 'PanelAlpha has not confirmed the connection yet. Try again.');
    }

    private function isFinalError(int $status, string $error): bool
    {
        if (in_array($error, ['authorization_pending', 'slow_down'], true)) {
            return false;
        }

        return $status >= 400 && $status < 500 && $status !== 429;
    }

    public function cancel(Request $request): JsonResponse
    {
        $pending = PendingHubConnect::of($request);
        PendingHubConnect::forget($request);
        if ($pending !== null) {
            $this->cancelOnHub($pending->deviceCode);
        }

        return new JsonResponse(['status' => 'cancelled']);
    }

    /**
     * `POST /api/community/hub/disconnect`: the Settings "Disconnect" button. The
     * Hub is told and the pairing forgotten whatever it answers; a panel that
     * is not paired answers the same way. Refused (409) while the signed-in
     * user's password is generated: the pairing is then their only way in.
     */
    public function disconnect(Request $request, HubDisconnection $disconnection): JsonResponse
    {
        // The Hub login needs the pairing, and a generated password is unknown to the user.
        $user = $request->user();
        if ($user instanceof Model && (bool) $user->getAttribute('password_generated')) {
            return $this->error('Set a password in My account before disconnecting.', 409);
        }
        $disconnection->run();

        return new JsonResponse(['status' => 'disconnected'] + $this->pairing->summary());
    }

    /**
     * @param  array<string, mixed>  $answer  the approved poll answer
     */
    private function activate(Request $request, array $answer, PendingHubConnect $pending): JsonResponse
    {
        $store = $this->activation->storer($answer, $pending->adminUrl);
        if ($store === null) {
            return $this->result('expired', 'PanelAlpha sent an incomplete answer. Start again.');
        }

        $setupRequired = $this->setupState->required();
        // A guest whose setup was finished by someone else while the Hub was polled.
        if (! $setupRequired && $request->user() === null) {
            $this->cancelOnHub($pending->deviceCode);

            return $this->error(self::ALREADY_DONE, 409);
        }

        // Hub sign-in takes only the approver's tickets, so the pairing must name them: no `user` (an
        // impersonated Hub session, a deleted account) pairs nothing, and the Hub's approval is closed.
        $approver = HubConnectedUser::fromAnswer($answer);
        if ($approver === null || $approver->id === null) {
            $this->cancelOnHub($pending->deviceCode);

            return $this->result('unsupported', $setupRequired
                ? 'PanelAlpha did not say which account approved the connection, so the panel cannot be set up this way. Use the form instead.'
                : 'PanelAlpha did not say which account approved the connection. Approve it again while signed in to your own PanelAlpha account.');
        }

        if (! $setupRequired) {
            $store();
            $reported = $this->activation->sendFirstReport();

            // A 401 on the first report makes the client forget the pairing again.
            if (! $this->pairing->isPaired()) {
                return $this->result('expired', 'PanelAlpha did not accept the connection. Start again.');
            }
            Log::info('Connected to PanelAlpha', ['by' => $approver->email]);

            return new JsonResponse(['status' => 'connected', 'reported' => $reported] + $this->pairing->summary());
        }

        return $this->activateWithSetup($approver, $pending, $store);
    }

    /**
     * The first-run setup through Connect: the admin comes from the Hub
     * account that approved. The user, the server name, the pairing and the
     * first report share one transaction.
     *
     * @param  Closure(): void  $store
     */
    private function activateWithSetup(HubConnectedUser $user, PendingHubConnect $pending, Closure $store): JsonResponse
    {
        $reported = false;
        try {
            $this->setup->run(
                fn (): Authenticatable => $this->users->createWithGeneratedPassword($user->email, $user->name),
                (string) $pending->serverName,
                function () use ($store, &$reported): void {
                    // A 401 on the first report throws PairingRejected: no admin may be left on an unpaired panel.
                    $reported = $this->activation->storeAndReport($store);
                },
            );
        } catch (SetupAlreadyDone) {
            // A local submit won the race: the Hub must not keep an unconfirmed pairing.
            $this->cancelOnHub($pending->deviceCode);

            return $this->error(self::ALREADY_DONE, 409);
        } catch (PairingRejected) {
            // The rollback undid the report's own forget; this drops the cached settings.
            $this->pairing->forget();

            return $this->result('expired', 'PanelAlpha did not accept the connection. Start again.');
        } catch (Throwable $e) {
            // The rollback left nothing behind, but the Hub holds an approval nobody can finish.
            Log::warning('PanelAlpha Hub setup failed', ['exception' => $e::class]);
            $this->pairing->forget();
            $this->cancelOnHub($pending->deviceCode);

            return $this->result('expired', 'The setup could not be finished. Start again.');
        }
        Log::info('Connected to PanelAlpha', ['by' => $user->email, 'admin_created' => true]);

        return new JsonResponse(['status' => 'connected', 'reported' => $reported, 'setup_completed' => true] + $this->pairing->summary());
    }

    private function cancelOnHub(string $deviceCode): void
    {
        try {
            $this->hub->cancelConnectRequest($deviceCode);
        } catch (Throwable $e) {
            // An unconfirmed pairing expires on the Hub anyway.
            Log::warning('PanelAlpha Hub cancel failed', ['exception' => $e::class]);
        }
    }

    private function result(string $status, string $message): JsonResponse
    {
        return new JsonResponse(['status' => $status, 'message' => $message]);
    }
}
