<?php

namespace PanelAlpha\AiConsole\Compaction;

use Laravel\Ai\Messages\Message;
use PanelAlpha\AiConsole\Agents\CompactionAgent;
use PanelAlpha\AiConsole\Support\ConsoleProvider;
use PanelAlpha\AiConsole\Support\Settings;

/**
 * Sends the compaction request to the model: the summary so far plus the
 * transcript of the messages that leave the context, answered by one summary
 * that replaces both (laravel/ai#669, summarisation strategy).
 */
final class Summarizer
{
    public function __construct(private readonly ConsoleProvider $provider) {}

    /**
     * @param  iterable<Message>  $messages
     * @param  string|null  $currentRequest  the request of the running turn, which stays in the context verbatim
     */
    public function summarize(?string $previousSummary, iterable $messages, ?string $currentRequest = null): string
    {
        $transcript = (new Transcript(Settings::int('compaction.tool_result_chars', 4000)))->render($messages);
        $transcript = self::fit($transcript, Settings::int('compaction.max_transcript_chars', 400000));

        $prompt = '';
        if ($previousSummary !== null && trim($previousSummary) !== '') {
            $prompt .= "<previous_summary>\n".trim($previousSummary)."\n</previous_summary>\n\n";
        }
        $prompt .= "<transcript>\n".$transcript."\n</transcript>\n\n";
        if ($currentRequest !== null && trim($currentRequest) !== '') {
            $prompt .= "<current_request>\n".trim($currentRequest)."\n</current_request>\n"
                ."The agent is working on this request now and keeps it verbatim: summarise the transcript as the work done on it so far, without repeating it.\n\n";
        }
        $prompt .= 'Write the new summary now.';

        $this->provider->apply();
        $response = CompactionAgent::make()->prompt(
            $prompt,
            provider: $this->provider->name(),
            model: $this->provider->compactionModel(),
        );

        return trim($response->text);
    }

    /**
     * Keep the start and the end of an oversized transcript: the start holds
     * the goals, the end what was being done when the history was cut.
     */
    public static function fit(string $transcript, int $maxChars): string
    {
        if ($maxChars <= 0 || mb_strlen($transcript) <= $maxChars) {
            return $transcript;
        }

        $head = intdiv($maxChars * 3, 10);
        $tail = $maxChars - $head;

        return mb_substr($transcript, 0, $head)
            ."\n\n[… the middle of the transcript was cut to fit …]\n\n"
            .mb_substr($transcript, -$tail);
    }
}
