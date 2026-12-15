<?php

namespace PanelAlpha\AiConsole\Runs;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Laravel\Ai\Agents\ConversationTitleAgent;
use Laravel\Ai\Approvals\Decision;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Exceptions\InsufficientCreditsException;
use Laravel\Ai\Exceptions\InvalidApiKeyException;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Files\Image;
use Laravel\Ai\Jobs\BroadcastAgent;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Responses\Data\Step;
use Laravel\Ai\Responses\Data\ToolResult;
use Laravel\Ai\Responses\StreamedAgentResponse;
use Laravel\Mcp\Client\Exceptions\AuthorizationRequiredException;
use Laravel\Mcp\Exceptions\ClientException;
use PanelAlpha\AiConsole\Agents\ConsoleAgent;
use PanelAlpha\AiConsole\Broadcasting\ConsoleEvents;
use PanelAlpha\AiConsole\Files\ConsoleFiles;
use PanelAlpha\AiConsole\Models\ConsoleConversation;
use PanelAlpha\AiConsole\PanelAlphaAi\PanelAlphaAi;
use PanelAlpha\AiConsole\Storage\ConsoleConversationStore;
use PanelAlpha\AiConsole\Support\ConsoleProvider;
use PanelAlpha\AiConsole\Support\Settings;
use PanelAlpha\ClientArea\Access\SingleUserMode;
use PanelAlpha\ClientArea\Contracts\PanelUser;
use PanelAlpha\ClientArea\Contracts\UserActionGate;
use PanelAlpha\ClientArea\Support\DemoMode;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use Throwable;

/**
 * Starts and settles a console turn on laravel/ai's queued broadcasting: the
 * agent goes to `broadcastOnQueue()` (laravel/ai's `BroadcastAgent` job, on
 * the long worker: `database-long`, queue `long`), which streams the run and
 * broadcasts every event on the user's channel; its `then` and `catch`
 * callbacks settle the conversation. laravel/ai stores the turn
 * (`RememberConversation`); the start and the context size of each step come
 * from laravel/ai's own events (`TracksConsoleTurns`).
 */
final class ConsoleTurns
{
    /** The title a conversation has until its first turn names it. */
    public const UNTITLED = 'New conversation';

    /** What laravel/ai answers a call the run had no step left for (`TextGenerationLoop`). */
    public const STEP_LIMIT_RESULT = 'The agent reached its maximum number of steps without running this tool call.';

    /**
     * The code of a failed turn whose free PanelAlpha AI limit is used up
     * (`error_code`, next to the message): the page offers the upgrade on it
     * when `upgrade` says so ({@see upgradeOffered()}).
     */
    public const string LIMIT_REACHED = 'panelalpha_ai_limit_reached';

    /** What the model reads for a call the user rejected with a reason: this, then the reason. */
    public const REJECTED_WITH_REASON = 'The user rejected this tool call: ';

    /**
     * Queue a turn: a user message (with images on the `local` disk) or the
     * user's decisions on the tool calls a turn paused on.
     *
     * @param  list<string>  $images
     * @param  array<string, bool>|null  $decisions  tool call id => approved
     * @param  array<string, string>  $reasons  tool call id => why the user rejected it (the turn goes on with it)
     * @return string the turn's invocation id (every broadcast event carries it)
     */
    public function start(PanelUser $user, ConsoleConversation $state, ?string $prompt, array $images = [], ?array $decisions = null, array $reasons = []): string
    {
        app(ConsoleProvider::class)->apply();

        $agent = (new ConsoleAgent($state))->continue($state->id, as: $user);
        $input = $decisions !== null ? self::decisions($decisions, $reasons) : (string) $prompt;
        $attachments = $decisions !== null ? [] : array_map(static fn (string $path) => Image::fromStorage($path, ConsoleFiles::DISK), $images);

        $queued = $agent->broadcastOnQueue($input, ConsoleEvents::channel($user), $attachments);
        $job = $queued->getJob();
        if (! $job instanceof BroadcastAgent) {
            throw new \UnexpectedValueException('laravel/ai queued no BroadcastAgent job.');
        }
        $invocationId = $job->invocationId;
        $agent->turn = $invocationId;

        $connection = Settings::string('queue.connection', '');
        if ($connection !== '') {
            $job->onConnection($connection);
        }
        $queue = Settings::string('queue.name', '');
        if ($queue !== '') {
            $job->onQueue($queue);
        }

        $conversationId = $state->id;
        $userId = $state->user_id;
        // An untitled conversation is named after the turn (`name()` keeps any title it already has).
        $titlePrompt = $decisions === null ? $prompt : null;
        $queued
            ->then(static fn (StreamedAgentResponse $response) => app(self::class)->finished($conversationId, $invocationId, $response, $titlePrompt))
            ->catch(static fn (Throwable $e) => app(self::class)->failed($conversationId, $userId, $invocationId, $prompt, $images, $e));

        $state->forceFill([
            'status' => ConsoleConversation::STATUS_QUEUED,
            'invocation_id' => $invocationId,
            'running_since' => null,
            'last_error' => null,
            'last_error_code' => null,
        ])->save();
        app(ConsoleEvents::class)->send($state, 'turn_queued');

        // The job is dispatched when `$queued` goes, here.
        unset($queued);

        return $invocationId;
    }

    /** laravel/ai's `then`: the run streamed to its end (or stopped, or paused for approval). */
    public function finished(string $conversationId, string $invocationId, StreamedAgentResponse $response, ?string $titlePrompt): void
    {
        $state = $this->current($conversationId, $invocationId);
        if ($state === null) {
            return;
        }

        $status = match (true) {
            $response->hasPendingApprovals() => 'awaiting_approval',
            StopSignal::requested($invocationId) => 'stopped',
            self::ranOutOfSteps($response) => 'step_limit',
            default => 'completed',
        };
        StopSignal::clear($invocationId);
        $this->settle($state, $status === 'awaiting_approval' ? ConsoleConversation::STATUS_AWAITING_APPROVAL : ConsoleConversation::STATUS_IDLE);
        app(ConsoleEvents::class)->send($state, 'turn_finished', ['invocation_id' => $invocationId, 'status' => $status]);

        if ($titlePrompt !== null && $status !== 'stopped') {
            $this->name($state, $titlePrompt);
        }
    }

    /** The run used every step it had: laravel/ai answered its last calls without running them. */
    public static function ranOutOfSteps(StreamedAgentResponse $response): bool
    {
        $last = $response->steps->last();
        if (! $last instanceof Step) {
            return false;
        }
        foreach ($last->toolResults as $result) {
            if ($result instanceof ToolResult && $result->result === self::STEP_LIMIT_RESULT) {
                return true;
            }
        }

        return false;
    }

    /**
     * laravel/ai's `catch`: the job failed (laravel/ai has already broadcast
     * its `stream_failed`). laravel/ai records a failed turn only from its
     * first completed step on, so the user's message is kept here otherwise.
     *
     * @param  list<string>  $images
     */
    public function failed(string $conversationId, int $userId, string $invocationId, ?string $prompt, array $images, Throwable $e): void
    {
        $state = $this->current($conversationId, $invocationId);
        if ($state === null) {
            return;
        }

        $user = self::user($userId);
        if ($user !== null && $prompt !== null && ! $this->storedSince($state, $state->running_since ?? $state->updated_at)) {
            app(ConsoleConversationStore::class)->storeUserMessage(
                $state->id,
                Conversation::participantType($user),
                Conversation::participantKey($user),
                ConsoleAgent::class,
                new UserMessage($prompt, array_map(static fn (string $path) => Image::fromStorage($path, ConsoleFiles::DISK), $images)),
            );
        }

        StopSignal::clear($invocationId);
        if ($e instanceof InvalidApiKeyException && app(ConsoleProvider::class)->free()) {
            // The gateway no longer knows the Hub's key (revoked, rotated): the next turn asks the Hub for a new one.
            app(PanelAlphaAi::class)->refused();
        }
        // The panel's MCP server refuses every call of a user who must first change their password
        // or set up the forced 2FA (it became so during the turn): say that, not "check Connect AI".
        $pending = $user !== null && $e instanceof AuthorizationRequiredException ? app(UserActionGate::class)->refusal($user) : null;
        $message = $pending ?? self::errorMessage($e);
        $code = $pending === null ? self::errorCode($e) : null;
        $this->settle($state, ConsoleConversation::STATUS_FAILED, $message, $code);
        app(ConsoleEvents::class)->send($state, 'turn_finished', [
            'invocation_id' => $invocationId,
            'status' => 'failed',
            'error' => $message,
            'error_code' => $code,
            'upgrade' => self::upgradeOffered($code),
        ]);
    }

    /** The conversation, while this turn is still its current one. */
    private function current(string $conversationId, string $invocationId): ?ConsoleConversation
    {
        $state = ConsoleConversation::query()->find($conversationId);

        return $state !== null && $state->invocation_id === $invocationId ? $state : null;
    }

    private function settle(ConsoleConversation $state, string $status, ?string $error = null, ?string $code = null): void
    {
        $state->forceFill([
            'status' => $status,
            // A paused turn is resumed by the same conversation's decisions.
            'invocation_id' => $status === ConsoleConversation::STATUS_AWAITING_APPROVAL ? $state->invocation_id : null,
            'running_since' => null,
            'last_error' => $error,
            'last_error_code' => $code,
        ])->save();

        Conversation::query()->whereKey($state->id)->update(['updated_at' => now()]);
    }

    private function storedSince(ConsoleConversation $state, mixed $since): bool
    {
        return app(ConsoleConversationStore::class)->userMessageSince($state->id, $since instanceof \DateTimeInterface ? $since : now()->subHour());
    }

    /** Name an untitled conversation from the message of its first answered turn (laravel/ai's title agent). */
    private function name(ConsoleConversation $state, string $prompt): void
    {
        $conversation = Conversation::query()->find($state->id);
        if (! $conversation instanceof Conversation || $conversation->getAttribute('title') !== self::UNTITLED) {
            return;
        }

        try {
            $named = trim(ConversationTitleAgent::make()->prompt(Str::limit($prompt, 500), provider: app(ConsoleProvider::class)->name())->text);
        } catch (Throwable $e) {
            report($e);
            $named = '';
        }
        $named = Str::limit(trim($named !== '' ? $named : $prompt, " \t\n\r\0\x0B\"'"), 100);
        if ($named === '') {
            return;
        }

        $conversation->forceFill(['title' => $named])->save();
        app(ConsoleEvents::class)->send($state, 'conversation_updated', ['title' => $named]);
    }

    /**
     * laravel/ai ends the turn on a bare rejection and goes on when the
     * rejection says why: the reason is what the model reads as the result.
     *
     * @param  array<string, bool>  $decisions
     * @param  array<string, string>  $reasons
     */
    private static function decisions(array $decisions, array $reasons): Decisions
    {
        $mapped = [];
        foreach ($decisions as $id => $approved) {
            $reason = $reasons[$id] ?? null;
            $mapped[$id] = match (true) {
                $approved => Decision::approve(),
                $reason !== null => Decision::reject(self::REJECTED_WITH_REASON.$reason),
                default => Decision::reject(),
            };
        }

        return Decisions::from($mapped);
    }

    public static function user(int $userId): ?PanelUser
    {
        $guard = Payload::string(config('auth.defaults.guard'));
        $provider = Auth::createUserProvider(Payload::nullableString(config('auth.guards.'.$guard.'.provider')));
        $user = $provider?->retrieveById($userId);

        return $user instanceof PanelUser ? $user : null;
    }

    public static function displayName(Authenticatable $user): string
    {
        if ($user instanceof Model) {
            foreach (['name', 'first_name', 'email'] as $attribute) {
                $value = Payload::nullableString($user->getAttribute($attribute));
                if ($value !== null && $value !== '') {
                    return $value;
                }
            }
        }

        return 'the signed-in user';
    }

    /** What the user is told when a turn fails: the cause, never a secret. */
    public static function errorMessage(Throwable $e): string
    {
        $free = app(ConsoleProvider::class)->free();

        return match (true) {
            // LiteLLM's answer once the key's (or its team's) budget is spent, whatever the provider.
            self::budgetExceeded($e) => self::budgetMessage($free),
            $free && $e instanceof InvalidApiKeyException => 'PanelAlpha AI refused the key. A new key is fetched with your next message.',
            $free && $e instanceof RateLimitedException => self::freeRateMessage(),
            $free && $e instanceof InsufficientCreditsException => self::freeCapacityMessage(),
            $e instanceof AuthorizationRequiredException => 'The panel refused the AI Console\'s MCP key. Check Connect AI, then send the message again.',
            $e instanceof EngineException => 'The Engine could not be reached: '.Str::limit($e->getMessage(), 300),
            $e instanceof ClientException => 'The panel\'s MCP tools failed: '.Str::limit($e->getMessage(), 300),
            $e instanceof InvalidApiKeyException => 'The model provider refused the API key. Check it in Model settings.',
            $e instanceof RateLimitedException => 'The model provider is limiting requests. Wait a moment, then retry.',
            $e instanceof InsufficientCreditsException => 'The model provider account has no credits left.',
            $e instanceof ProviderOverloadedException, $e instanceof ProviderConnectionException => 'The model provider could not be reached or is overloaded. Retry in a moment.',
            // The Engine's calls throw their own exceptions above, so an HTTP error here is the model provider's.
            $e instanceof RequestException => self::providerRefused($e),
            default => Str::limit($e->getMessage() !== '' ? $e->getMessage() : $e::class, 500),
        };
    }

    /**
     * The code the page acts on next to the message ({@see LIMIT_REACHED}),
     * or null when the message is all there is.
     */
    public static function errorCode(Throwable $e): ?string
    {
        return app(ConsoleProvider::class)->free() && self::budgetExceeded($e) ? self::LIMIT_REACHED : null;
    }

    /**
     * Whether a failed turn with this code offers the upgrade (`upgrade`):
     * on the Community panel (single-user: its owner chose PanelAlpha AI)
     * while the Hub gives the account the free plan, which an upgrade
     * raises. Never on a demo panel, which refuses the upgrade link, and
     * never to a client of a paid edition, whose administrator chooses the
     * model.
     */
    public static function upgradeOffered(?string $code): bool
    {
        return $code === self::LIMIT_REACHED
            && ! DemoMode::on()
            && SingleUserMode::active(app())
            && app(PanelAlphaAi::class)->freePlan();
    }

    /**
     * LiteLLM refuses a key or team past its `max_budget` with
     * `{"error": {"type": "budget_exceeded", "message": "Budget has been exceeded! …"}}` (HTTP 400).
     */
    private static function budgetExceeded(Throwable $e): bool
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof RequestException) {
                $message = Payload::nullableString($cause->response->json('error.message')) ?? '';

                return $cause->response->json('error.type') === 'budget_exceeded'
                    || str_contains(strtolower($message), 'budget has been exceeded');
            }
        }

        return false;
    }

    private static function budgetMessage(bool $free): string
    {
        if (! $free) {
            return 'The model gateway refused the request: the API key\'s budget is used up.';
        }
        $resets = app(PanelAlphaAi::class)->resetsAt();
        $parts = [self::text('used_up')];
        if ($resets !== null) {
            $parts[] = self::text('renews', ['date' => Carbon::parse($resets)->toFormattedDateString()]);
        }
        $parts[] = match (true) {
            // A client of a multi-user panel sets no model: the administrator does, in the Admin Area.
            ! SingleUserMode::active(app()) => self::text('ask_admin'),
            // The page links the upgrade next to this sentence (`upgrade`).
            self::upgradeOffered(self::LIMIT_REACHED) => self::text('upgrade'),
            default => self::text('own_provider'),
        };

        return implode(' ', $parts);
    }

    /**
     * A sentence of the free limit's message (`ai-console::console.limit.*`).
     *
     * @param  array<string, string>  $replace
     */
    private static function text(string $key, array $replace = []): string
    {
        return Payload::string(__('ai-console::console.limit.'.$key, $replace));
    }

    private static function freeCapacityMessage(): string
    {
        return SingleUserMode::active(app())
            ? 'PanelAlpha AI is out of capacity right now. Try again later, or use your own model provider in AI Console settings.'
            : 'PanelAlpha AI is out of capacity right now. Try again later.';
    }

    private static function freeRateMessage(): string
    {
        $rpm = app(PanelAlphaAi::class)->limit('rpm');

        return $rpm !== null
            ? "PanelAlpha AI allows {$rpm} requests a minute. Wait a moment, then retry."
            : 'PanelAlpha AI is limiting requests. Wait a moment, then retry.';
    }

    /** A provider's HTTP error: its status and the message it gave, if any (never the request, which carries the key). */
    private static function providerRefused(RequestException $e): string
    {
        $status = $e->response->status();
        $reason = Payload::nullableString($e->response->json('error.message')) ?? Payload::nullableString($e->response->json('message'));
        $hint = in_array($status, [400, 403, 404, 422], true) ? ' Check the model name and the API key in Model settings.' : '';

        return Str::limit("The model provider refused the request (HTTP {$status})".($reason !== null ? ': '.trim($reason) : '.').$hint, 500);
    }
}
