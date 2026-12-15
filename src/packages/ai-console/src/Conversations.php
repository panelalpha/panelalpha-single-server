<?php

namespace PanelAlpha\AiConsole;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Models\Conversation;
use PanelAlpha\AiConsole\Broadcasting\ConsoleEvents;
use PanelAlpha\AiConsole\Files\ConsoleFiles;
use PanelAlpha\AiConsole\Jobs\CompactConsoleConversation;
use PanelAlpha\AiConsole\Models\ConsoleConversation;
use PanelAlpha\AiConsole\Models\ConsoleToolDecision;
use PanelAlpha\AiConsole\Runs\ConsoleTurns;
use PanelAlpha\AiConsole\Runs\StopSignal;
use PanelAlpha\AiConsole\Storage\ConsoleConversationStore;
use PanelAlpha\AiConsole\Support\ConsoleApprovals;
use PanelAlpha\ClientArea\Contracts\PanelUser;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * A user's console conversations: many per user, each a laravel/ai
 * conversation (participant: the user) with the console's state next to it.
 * Every lookup is scoped to the owner; another user's id is a 404.
 */
final class Conversations
{
    public function __construct(
        private readonly ConsoleConversationStore $store,
        private readonly ConsoleFiles $files,
        private readonly ConsoleEvents $events,
        private readonly ConsoleTurns $turns,
    ) {}

    public function create(PanelUser $user): ConsoleConversation
    {
        return DB::transaction(function () use ($user): ConsoleConversation {
            $id = $this->store->storeConversation(
                Conversation::participantType($user),
                Conversation::participantKey($user),
                ConsoleTurns::UNTITLED,
            );

            return ConsoleConversation::query()->create(['id' => $id, 'user_id' => self::userId($user)]);
        });
    }

    public function find(PanelUser $user, string $id): ConsoleConversation
    {
        $state = ConsoleConversation::query()->where('user_id', self::userId($user))->find($id);
        // laravel/ai's own ownership check on its conversation row, too.
        abort_if($state === null || ! $this->store->conversationBelongsTo($id, Conversation::participantType($user), Conversation::participantKey($user)), 404);

        return $state;
    }

    /**
     * @param  list<UploadedFile>  $images
     */
    public function send(PanelUser $user, ConsoleConversation $state, string $message, array $images = []): string
    {
        $this->assertIdle($state, allowAwaiting: false);

        $paths = array_map(fn (UploadedFile $image): string => $this->files->storeUpload($state->id, $image), $images);

        return $this->turns->start($user, $state, $message, $paths);
    }

    /**
     * Run a failed turn again: its stored prompt (and images) is taken back
     * and sent as the new turn, so the conversation keeps it once.
     */
    public function retry(PanelUser $user, ConsoleConversation $state): string
    {
        abort_unless(Http\ConversationPresenter::status($state) === ConsoleConversation::STATUS_FAILED, 409, 'Only a failed turn can be retried.');
        $message = $this->store->unansweredUserMessage($state->id);
        abort_if($message === null, 409, 'The failed turn has no message to send again.');

        $directory = ConsoleFiles::directory($state->id).'/';
        $paths = [];
        foreach ($message['attachments'] as $attachment) {
            $path = Payload::nullableString($attachment['path'] ?? null);
            if ($path !== null && str_starts_with($path, $directory)) {
                $paths[] = $path;
            }
        }

        $this->store->forgetMessage($state->id, $message['id']);

        return $this->turns->start($user, $state, $message['content'], $paths);
    }

    /**
     * @param  array<string, bool>  $decisions  tool call id => approved
     * @param  array<string, string>  $reasons  tool call id => why the user rejected it
     * @param  list<string>  $allow  approved tool call ids whose tools the user allows for the rest of the conversation
     *
     * @throws ValidationException an `allow` that names no approved waiting call, or a call whose tools always ask
     */
    public function decide(PanelUser $user, ConsoleConversation $state, array $decisions, array $reasons = [], array $allow = []): string
    {
        abort_unless($state->status === ConsoleConversation::STATUS_AWAITING_APPROVAL, 409, 'The conversation is not waiting for an approval.');

        $pending = [];
        foreach ($this->store->pendingApprovalsFor($state->id) as $approval) {
            $pending[$approval->id] = $approval;
        }
        $decisions = array_intersect_key($decisions, $pending);
        abort_if($decisions === [], 422, 'Decide on the tool calls the conversation is waiting for.');

        $granted = [];
        foreach ($allow as $id) {
            $approval = $pending[$id] ?? null;
            if ($approval === null || ($decisions[$id] ?? false) !== true) {
                throw ValidationException::withMessages(['allow' => ['Only a tool call you approve now can be allowed for this chat.']]);
            }
            $names = ConsoleApprovals::grantNames($approval->tool, $approval->arguments);
            if (! ConsoleApprovals::grantable($names)) {
                throw ValidationException::withMessages(['allow' => [sprintf('%s always asks: it cannot be allowed for this chat.', Http\ConversationPresenter::toolName($approval->tool))]]);
            }
            $granted = [...$granted, ...$names];
        }
        if ($granted !== []) {
            // A tool keeps the time it was first allowed.
            $times = $state->allowed_tools_at ?? [];
            foreach ($granted as $name) {
                $times[$name] ??= now()->toIso8601String();
            }
            $state->forceFill([
                'allowed_tools' => array_values(array_unique([...$state->allowedTools(), ...$granted])),
                'allowed_tools_at' => $times,
            ])->save();
        }

        return $this->turns->start($user, $state, null, decisions: $decisions, reasons: array_intersect_key($reasons, $decisions));
    }

    /**
     * Keep only these of the conversation's allowed tools (a revoke): the
     * list may only shrink here; a tool is allowed from its approval card.
     *
     * @param  list<string>  $tools
     *
     * @throws ValidationException a tool the conversation does not allow
     */
    public function keepAllowedTools(ConsoleConversation $state, array $tools): void
    {
        $current = $state->allowedTools();
        $unknown = array_values(array_diff($tools, $current));
        if ($unknown !== []) {
            throw ValidationException::withMessages(['allowed_tools' => [sprintf('Only allowed tools can be kept; %s is not allowed in this conversation.', $unknown[0])]]);
        }

        $kept = array_values(array_intersect($current, $tools));
        $times = array_intersect_key($state->allowed_tools_at ?? [], array_flip($kept));
        $state->forceFill([
            'allowed_tools' => $kept === [] ? null : $kept,
            'allowed_tools_at' => $times === [] ? null : $times,
        ])->save();
    }

    public function compact(PanelUser $user, ConsoleConversation $state): string
    {
        $this->assertIdle($state, allowAwaiting: false);

        $invocationId = (string) Str::uuid7();
        $state->forceFill(['status' => ConsoleConversation::STATUS_QUEUED, 'invocation_id' => $invocationId, 'running_since' => null, 'last_error' => null, 'last_error_code' => null])->save();
        dispatch(new CompactConsoleConversation($state->id, self::userId($user), $invocationId));
        $this->events->send($state, 'turn_queued');

        return $invocationId;
    }

    /** Stop the running turn: it ends before its next step, or at once when it is only queued. */
    public function stop(PanelUser $user, ConsoleConversation $state): void
    {
        $invocationId = $state->invocation_id;
        if ($invocationId === null || ! $state->isBusy()) {
            return;
        }

        StopSignal::request($invocationId);

        if ($state->status === ConsoleConversation::STATUS_QUEUED) {
            $state->forceFill(['status' => ConsoleConversation::STATUS_IDLE, 'invocation_id' => null, 'running_since' => null])->save();
            $this->events->send($state, 'turn_finished', ['invocation_id' => $invocationId, 'status' => 'stopped']);
        }
    }

    public function rename(ConsoleConversation $state, string $title): void
    {
        Conversation::query()->whereKey($state->id)->update(['title' => Str::limit(trim($title), 100, ''), 'updated_at' => now()]);
    }

    public function delete(ConsoleConversation $state): void
    {
        if ($state->invocation_id !== null) {
            StopSignal::request($state->invocation_id);
        }

        DB::transaction(function () use ($state): void {
            $conversation = Conversation::query()->find($state->id);
            if ($conversation instanceof Conversation) {
                $conversation->messages()->delete();
                $conversation->delete();
            }
            ConsoleToolDecision::query()->where('conversation_id', $state->id)->delete();
            $state->delete();
        });
        $this->files->forget($state->id);
    }

    private function assertIdle(ConsoleConversation $state, bool $allowAwaiting): void
    {
        $status = Http\ConversationPresenter::status($state);
        abort_if(in_array($status, ConsoleConversation::BUSY, true), 409, 'A turn is already running in this conversation.');
        abort_if(! $allowAwaiting && $status === ConsoleConversation::STATUS_AWAITING_APPROVAL, 409, 'Approve or reject the waiting tool calls first.');
    }

    public static function userId(PanelUser $user): int
    {
        $id = Payload::int($user->getAuthIdentifier());
        abort_if($id === null, 401);

        return $id;
    }
}
