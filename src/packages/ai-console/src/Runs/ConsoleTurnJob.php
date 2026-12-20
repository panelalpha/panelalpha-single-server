<?php

namespace PanelAlpha\AiConsole\Runs;

use Closure;
use Illuminate\Broadcasting\Channel;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Jobs\BroadcastAgent;
use Laravel\Ai\Responses\StreamedAgentResponse;
use Throwable;

/**
 * A console turn on the queue: laravel/ai's `BroadcastAgent`, whose end and
 * failure go to {@see ConsoleTurns::finished()} and {@see ConsoleTurns::failed()}
 * from plain ids. laravel/ai's own `then`/`catch` keep closures in the job
 * (`SerializableClosure`), and a closure is rebuilt from its source file,
 * which the encoded paid image cannot read: the worker could not even
 * unserialize the job, so the turn stayed "queued" (#389). This job holds
 * no closure.
 */
final class ConsoleTurnJob extends BroadcastAgent
{
    /**
     * @param  Channel|array<int, Channel>  $channels
     * @param  list<mixed>  $attachments
     * @param  list<string>  $images  the user's images on the console disk (kept for a failed turn)
     */
    public function __construct(
        Agent $agent,
        Decisions|string $prompt,
        Channel|array $channels,
        array $attachments,
        public string $conversationId,
        public int $userId,
        public ?string $userPrompt,
        public ?string $titlePrompt,
        public array $images = [],
    ) {
        parent::__construct($agent, $prompt, $channels, $attachments);
    }

    protected function withCallbacks(Closure $action): mixed
    {
        $response = $action();
        if ($response instanceof StreamedAgentResponse) {
            app(ConsoleTurns::class)->finished($this->conversationId, $this->invocationId, $response, $this->titlePrompt);
        }

        return $response;
    }

    public function failed(Throwable $exception): void
    {
        try {
            parent::failed($exception);
        } finally {
            app(ConsoleTurns::class)->failed($this->conversationId, $this->userId, $this->invocationId, $this->userPrompt, $this->images, $exception);
        }
    }
}
