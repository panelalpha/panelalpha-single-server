<?php

namespace PanelAlpha\AiConsole\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Models\Conversation;
use PanelAlpha\AiConsole\Conversations;
use PanelAlpha\AiConsole\Files\ConsoleFiles;
use PanelAlpha\AiConsole\Http\ConversationActivity;
use PanelAlpha\AiConsole\Http\ConversationPresenter;
use PanelAlpha\AiConsole\Models\ConsoleConversation;
use PanelAlpha\AiConsole\PanelAlphaAi\PanelAlphaAi;
use PanelAlpha\AiConsole\PanelAlphaAi\PanelAlphaAiException;
use PanelAlpha\AiConsole\Support\ConsoleProvider;
use PanelAlpha\AiConsole\Support\ConsoleSwitch;
use PanelAlpha\AiConsole\Support\Settings;
use PanelAlpha\ClientArea\Contracts\PanelUser;
use PanelAlpha\ClientArea\Support\Payload;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A user's console conversations. A turn runs in the queue and streams over
 * Reverb (`AiConsoleEvent` on the user's channel); these answers carry the ids.
 */
final class ConversationController extends Controller
{
    /** Images one message may carry, and their size (kB). */
    private const MAX_IMAGES = 4;

    private const MAX_IMAGE_KB = 5120;

    public function __construct(
        private readonly Conversations $conversations,
        private readonly ConversationPresenter $presenter,
        private readonly ConsoleProvider $provider,
        private readonly ConsoleFiles $files,
        private readonly ConversationActivity $activity,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $states = ConsoleConversation::query()->where('user_id', Conversations::userId($user))->get()->keyBy('id');

        // laravel/ai's conversations of this participant (the user), newest first.
        $conversations = Conversation::query()
            ->where('participant_type', Conversation::participantType($user))
            ->where('participant_id', Conversation::participantKey($user))
            ->whereKey($states->keys()->all())
            ->latest('updated_at')
            ->limit(200)
            ->get();

        return response()->json(['data' => $conversations->map(function (Conversation $conversation) use ($states): ?array {
            $state = $states->get(Payload::string($conversation->getKey()));

            return $state instanceof ConsoleConversation ? $this->presenter->summary($state, $conversation) : null;
        })->filter()->values()->all()]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $data = $this->validateMessage($request, required: false);

        $state = $this->conversations->create($user);
        if ($data['message'] !== null) {
            $this->assertConfigured();
            $this->conversations->send($user, $state, $data['message'], $data['images']);
            $state->refresh();
        }

        return response()->json(['data' => $this->presenter->detail($state)], 201);
    }

    public function show(Request $request, string $conversation): JsonResponse
    {
        $state = $this->conversations->find($this->user($request), $conversation);

        return response()->json(['data' => $this->presenter->detail($state)]);
    }

    /**
     * An older page of the thread: the rows before `before` (a message id, the
     * `cursor` of the page loaded last), newest first cut, oldest first sent.
     */
    public function messages(Request $request, string $conversation): JsonResponse
    {
        $state = $this->conversations->find($this->user($request), $conversation);
        $data = $request->validate([
            'before' => ['nullable', 'string', 'uuid'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.ConversationPresenter::MAX_PAGE_ROWS],
        ]);

        $limit = Payload::int($data['limit'] ?? null) ?? ConversationPresenter::PAGE_ROWS;

        return response()->json(['data' => $this->presenter->page($state, Settings::asString($data['before'] ?? null), $limit)]);
    }

    /** One tool call of a stored message with its whole result (the thread carries its start only). */
    public function toolCall(Request $request, string $conversation, string $message, string $call): JsonResponse
    {
        $state = $this->conversations->find($this->user($request), $conversation);
        $toolCall = $this->presenter->toolCall($state, $message, $call);
        abort_if($toolCall === null, 404);

        return response()->json(['data' => $toolCall]);
    }

    /**
     * The Activity tab: a page of the conversation's tool calls, newest first
     * (`search`: the calls whose tool, arguments or reason hold its words).
     */
    public function activity(Request $request, string $conversation): JsonResponse
    {
        $state = $this->conversations->find($this->user($request), $conversation);
        $data = $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.ConversationActivity::MAX_PAGE_SIZE],
            'search' => ['nullable', 'string', 'max:200'],
        ]);

        return response()->json($this->activity->page(
            $state,
            Payload::int($data['page'] ?? null) ?? 1,
            Payload::int($data['per_page'] ?? null) ?? ConversationActivity::PAGE_SIZE,
            Settings::asString($data['search'] ?? null),
        ));
    }

    /** The Files tab: the conversation's uploads and the images tools answered with, newest first. */
    public function files(Request $request, string $conversation): JsonResponse
    {
        $state = $this->conversations->find($this->user($request), $conversation);

        return response()->json(['data' => $this->activity->files($state)]);
    }

    /**
     * Rename the conversation (`title`) and/or revoke tools allowed for it
     * (`allowed_tools`: the ones to keep, a subset of the current list).
     */
    public function update(Request $request, string $conversation): JsonResponse
    {
        $state = $this->conversations->find($this->user($request), $conversation);
        $data = $request->validate([
            'title' => [$request->has('allowed_tools') ? 'sometimes' : 'required', 'string', 'max:100'],
            'allowed_tools' => ['sometimes', 'present', 'array', 'max:200'],
            'allowed_tools.*' => ['string', 'max:255'],
        ]);

        if (array_key_exists('allowed_tools', $data)) {
            $this->conversations->keepAllowedTools($state, Settings::asStrings($data['allowed_tools']));
        }
        if (array_key_exists('title', $data)) {
            $this->conversations->rename($state, $request->string('title')->toString());
        }

        return response()->json(['data' => $this->presenter->summary($state)]);
    }

    public function destroy(Request $request, string $conversation): JsonResponse
    {
        $state = $this->conversations->find($this->user($request), $conversation);
        $this->conversations->delete($state);

        return response()->json(['data' => ['id' => $conversation]]);
    }

    public function message(Request $request, string $conversation): JsonResponse
    {
        $user = $this->user($request);
        $state = $this->conversations->find($user, $conversation);
        $data = $this->validateMessage($request, required: true);
        $this->assertConfigured();

        $invocationId = $this->conversations->send($user, $state, (string) $data['message'], $data['images']);

        return response()->json(['data' => ['invocation_id' => $invocationId]], 202);
    }

    public function retry(Request $request, string $conversation): JsonResponse
    {
        $user = $this->user($request);
        $state = $this->conversations->find($user, $conversation);
        $this->assertConfigured();

        return response()->json(['data' => ['invocation_id' => $this->conversations->retry($user, $state)]], 202);
    }

    public function approvals(Request $request, string $conversation): JsonResponse
    {
        $user = $this->user($request);
        $state = $this->conversations->find($user, $conversation);
        $data = $request->validate([
            'decisions' => ['required', 'array', 'min:1', 'max:50'],
            'decisions.*' => ['required', 'boolean'],
            // Why a call was rejected: the model reads it and the turn goes on.
            'reasons' => ['nullable', 'array', 'max:50'],
            'reasons.*' => ['nullable', 'string', 'max:2000'],
            // Approved calls whose tools run without asking for the rest of the conversation.
            'allow' => ['nullable', 'array', 'max:50'],
            'allow.*' => ['string', 'max:255'],
        ]);
        $this->assertConfigured();

        $decisions = [];
        foreach ((array) $data['decisions'] as $id => $approved) {
            $decisions[(string) $id] = filter_var($approved, FILTER_VALIDATE_BOOLEAN);
        }
        $reasons = [];
        foreach ((array) ($data['reasons'] ?? []) as $id => $reason) {
            $reason = trim(Payload::string($reason));
            if ($reason !== '' && ($decisions[(string) $id] ?? true) === false) {
                $reasons[(string) $id] = $reason;
            }
        }

        $allow = array_values(array_unique(Settings::asStrings($data['allow'] ?? [])));

        return response()->json(['data' => ['invocation_id' => $this->conversations->decide($user, $state, $decisions, $reasons, $allow)]], 202);
    }

    public function stop(Request $request, string $conversation): JsonResponse
    {
        $user = $this->user($request);
        $state = $this->conversations->find($user, $conversation);
        $this->conversations->stop($user, $state);

        return response()->json(['data' => $this->presenter->summary($state->refresh())], 202);
    }

    public function compact(Request $request, string $conversation): JsonResponse
    {
        $user = $this->user($request);
        $state = $this->conversations->find($user, $conversation);
        $this->assertConfigured();

        return response()->json(['data' => ['invocation_id' => $this->conversations->compact($user, $state)]], 202);
    }

    public function file(Request $request, string $conversation, string $name): StreamedResponse
    {
        $state = $this->conversations->find($this->user($request), $conversation);
        $path = $this->files->path($state->id, $name);
        abort_if($path === null, 404);

        return Storage::disk(ConsoleFiles::DISK)->response($path, $name, [
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * @return array{message: string|null, images: list<UploadedFile>}
     */
    private function validateMessage(Request $request, bool $required): array
    {
        $data = $request->validate([
            'message' => [$required ? 'required' : 'nullable', 'string', 'max:20000'],
            'images' => ['nullable', 'array', 'max:'.self::MAX_IMAGES],
            'images.*' => ['file', 'mimetypes:'.implode(',', array_keys(ConsoleFiles::IMAGE_TYPES)), 'max:'.self::MAX_IMAGE_KB],
        ]);

        $message = $request->string('message')->trim()->toString();
        $images = array_values(array_filter((array) ($data['images'] ?? []), static fn (mixed $file): bool => $file instanceof UploadedFile));
        if ($message === '' && $images !== []) {
            $message = 'See the attached image.';
        }

        return ['message' => $message === '' ? null : $message, 'images' => $images];
    }

    private function assertConfigured(): void
    {
        abort_unless(app(ConsoleSwitch::class)->enabled(), 404);
        abort_unless($this->provider->configured(), 409, $this->provider->free()
            ? 'PanelAlpha AI is not ready: the panel must be connected to PanelAlpha and its terms accepted in the AI Console settings.'
            : 'The AI Console has no model yet. Set it up in the AI Console settings.');
        if ($this->provider->free()) {
            // The Hub's key, fetched here so its refusal is this request's answer, not a failed turn.
            try {
                app(PanelAlphaAi::class)->ensure();
            } catch (PanelAlphaAiException $e) {
                abort($e->status, $e->getMessage());
            }
        }
    }

    private function user(Request $request): PanelUser
    {
        $user = $request->user();
        abort_unless($user instanceof PanelUser, 401);

        return $user;
    }
}
