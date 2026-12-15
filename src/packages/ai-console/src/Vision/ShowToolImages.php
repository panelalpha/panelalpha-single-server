<?php

namespace PanelAlpha\AiConsole\Vision;

use Closure;
use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Files\Image;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\PendingStep;
use Laravel\Ai\Responses\Data\ToolResult;
use PanelAlpha\AiConsole\Files\ConsoleFiles;

/**
 * Step middleware that lets the model see the images its tools answered
 * with: a screenshot of `panel_site_preview`, an Engine tool's image. laravel/ai
 * sends a tool's result to the provider as text, so the images the results
 * name (`[image:<name>]`, {@see ConsoleFiles::MARKER}) go to the step after
 * them as one user message with the images attached.
 *
 * The message exists only in that step's request (`PendingStep::withMessages()`):
 * the run's history, what laravel/ai stores and what the compaction reads stay
 * as they were. It runs after `CompactContext`, on the history it kept.
 *
 * Only this conversation's own files are attached, at most
 * {@see Vision::MAX_IMAGES} per step and none above {@see Vision::MAX_BYTES};
 * nothing is attached when {@see Vision::seesImages()} says no.
 */
final class ShowToolImages
{
    public const string TEXT = 'The images returned by the tool calls above (the user sees them too). Look at them before you answer.';

    public function __construct(private readonly string $conversationId) {}

    public function handle(PendingStep $step, Closure $next): mixed
    {
        $vision = app(Vision::class);
        $images = $this->images($step->messages);
        if ($images === [] || ! $vision->seesImages($step->model)) {
            return $next($step);
        }

        $vision->attached($step->invocationId, $step->number, $step->model);
        $message = new UserMessage(self::TEXT, array_map(static fn (string $path) => Image::fromStorage($path, ConsoleFiles::DISK), $images));

        return $next($step->withMessages([...$step->messages, $message]));
    }

    /**
     * The disk paths of the images the newest tool results name: only when
     * the history ends with tool results (the step right after the calls, or
     * a resumed approval), only the conversation's own files.
     *
     * @param  array<array-key, Message>  $messages
     * @return list<string>
     */
    private function images(array $messages): array
    {
        $last = $messages === [] ? null : $messages[array_key_last($messages)];
        if (! $last instanceof ToolResultMessage) {
            return [];
        }

        $files = app(ConsoleFiles::class);
        $disk = Storage::disk(ConsoleFiles::DISK);
        $paths = [];
        foreach ($last->toolResults as $result) {
            if (! $result instanceof ToolResult) {
                continue;
            }
            preg_match_all('/\[image:([^\]\s]{1,100})\]/', $result->text(), $matches);
            foreach ($matches[1] as $name) {
                $path = $files->path($this->conversationId, $name);
                if ($path === null || in_array($path, $paths, true) || $disk->size($path) > Vision::MAX_BYTES) {
                    continue;
                }
                $paths[] = $path;
                if (count($paths) >= Vision::MAX_IMAGES) {
                    return $paths;
                }
            }
        }

        return $paths;
    }
}
