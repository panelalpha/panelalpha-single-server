<?php

namespace PanelAlpha\AiConsole\Compaction;

use Illuminate\Support\Str;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\MessageRole;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\Data\ToolResult;

/**
 * Renders laravel/ai messages as the plain-text transcript the compaction
 * model reads. Tool results are cut to a configured length: the summary needs
 * what a result said, not every byte of a log.
 */
final class Transcript
{
    public function __construct(private readonly int $toolResultChars = 4000) {}

    /**
     * @param  iterable<Message>  $messages
     */
    public function render(iterable $messages): string
    {
        $lines = [];
        foreach ($messages as $message) {
            $lines[] = $this->line($message);
        }

        return implode("\n\n", array_filter($lines, static fn (string $line): bool => $line !== ''));
    }

    private function line(Message $message): string
    {
        if ($message instanceof ToolResultMessage) {
            return $message->toolResults
                ->map(fn (ToolResult $result): string => sprintf(
                    '[tool result: %s%s] %s',
                    $result->name,
                    $result->failed ? ', failed' : ($result->denied ? ', denied by the user' : ''),
                    $this->clip($this->stringify($result->result)),
                ))
                ->implode("\n");
        }

        $content = trim((string) $message->content);

        if ($message instanceof AssistantMessage) {
            $calls = $message->toolCalls
                ->map(fn (ToolCall $call): string => sprintf('[tool call: %s %s]', $call->name, $this->clip($this->stringify($call->arguments))))
                ->implode("\n");

            return trim('ASSISTANT: '.$content."\n".$calls);
        }

        return match ($message->role) {
            MessageRole::User => 'USER: '.$content,
            MessageRole::Assistant => 'ASSISTANT: '.$content,
            default => $content,
        };
    }

    private function stringify(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }

        return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private function clip(string $text): string
    {
        return Str::limit($text, $this->toolResultChars, ' … [cut]');
    }
}
