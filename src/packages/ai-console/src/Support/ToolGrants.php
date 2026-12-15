<?php

namespace PanelAlpha\AiConsole\Support;

use PanelAlpha\AiConsole\Models\ConsoleConversation;
use PanelAlpha\AiConsole\Models\ConsolePreference;
use PanelAlpha\AiConsole\Models\ConsoleToolDecision;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * What lets one conversation's tool calls run without asking, read when a
 * call asks whether it needs an approval, so a change between the calls
 * counts for the next one: the tools the user allowed for the conversation
 * ("Allow for this chat", `ai_console_conversations.allowed_tools`) and the
 * conversation's user's auto-approve preference (`ai_console_preferences`);
 * and why each call that did not ask ran (`ai_console_tool_decisions`).
 */
final readonly class ToolGrants
{
    public function __construct(public string $conversationId) {}

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return ConsoleConversation::query()->find($this->conversationId)?->allowedTools() ?? [];
    }

    /**
     * Keep why a call ran without asking ({@see ConsoleApprovals::judge()}),
     * for the Activity tab; the call's first judgement counts (laravel/ai
     * judges a waiting call again when it resumes).
     */
    public function record(?string $toolCallId, ?string $ran): void
    {
        if ($toolCallId === null || $toolCallId === '' || $ran === null) {
            return;
        }

        ConsoleToolDecision::query()->insertOrIgnore([
            'conversation_id' => $this->conversationId,
            'tool_call_id' => mb_substr($toolCallId, 0, 255),
            'decision' => $ran,
            'created_at' => now(),
        ]);
    }

    /** Whether the conversation's user turned auto-approve on. */
    public function autoApprove(): bool
    {
        $userId = Payload::int(ConsoleConversation::query()->whereKey($this->conversationId)->value('user_id'));

        return $userId !== null && ConsolePreference::autoApprove($userId);
    }
}
