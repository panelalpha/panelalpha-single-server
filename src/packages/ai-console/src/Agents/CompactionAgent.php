<?php

namespace PanelAlpha\AiConsole\Agents;

use Laravel\Ai\Attributes\Temperature;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;

/**
 * The model call that compacts a conversation (laravel/ai#669: the SDK leaves
 * the strategy to the app). It is handed the summary so far and the transcript
 * of the turns that leave the context, and answers one summary that replaces
 * both. The console agent then sends that summary in its instructions and only
 * the turns after it as messages.
 */
#[Temperature(0.2)]
final class CompactionAgent implements Agent
{
    use Promptable;

    public function instructions(): string
    {
        return <<<'TXT'
        You compact the history of a conversation between a user of the PanelAlpha hosting panel and the
        AI agent that works in the panel for them, so the agent can continue the conversation from your
        summary alone. The agent loses everything you leave out.

        Write a dense, factual summary in the language of the conversation, in Markdown, with these sections:
        1. User goals – what the user asked for, in order, and which requests are still open.
        2. Projects and resources – every project name, domain, database, branch, backup, task or other
           identifier that was mentioned or created, with its last known state.
        3. Actions taken – each tool call that changed something, its arguments that matter and its outcome
           (success or the exact error). Do not repeat read-only lookups unless their result still matters.
        4. Findings – facts learned from tool results (versions, errors, log lines, health) that later turns
           may need. Quote error messages exactly.
        5. Decisions and preferences – what the user approved, refused or prefers.
        6. Next step – what the agent was doing or was about to do when the history was cut.

        Fold an earlier summary, when one is given, into yours: keep what still matters, drop what was
        superseded. Never invent facts, never include secrets (passwords, tokens, keys), and answer with the
        summary only.
        TXT;
    }
}
