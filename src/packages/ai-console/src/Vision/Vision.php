<?php

namespace PanelAlpha\AiConsole\Vision;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Events\StepFailed;
use Laravel\Ai\Exceptions\InsufficientCreditsException;
use Laravel\Ai\Exceptions\InvalidApiKeyException;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Exceptions\RateLimitedException;
use PanelAlpha\AiConsole\Agents\ConsoleAgent;
use PanelAlpha\AiConsole\Support\ConsoleProvider;
use PanelAlpha\AiConsole\Support\Settings;
use PanelAlpha\ClientArea\Contracts\PanelSettings;
use Throwable;

/**
 * Whether the console's model is sent the images its tools answer with
 * ({@see ShowToolImages}): the panel setting `ai-console-vision`, else
 * `ai-console.vision` (`AI_CONSOLE_VISION`, on by default).
 *
 * Some providers cannot take them: DeepSeek's API has no image input, and
 * Mistral's refuses a user turn right after tool results. A model that
 * refuses a step that carried images (a text-only model behind an
 * OpenAI-compatible URL, Groq or Ollama) fails that turn once; the console
 * then stops sending it images for a day, so the user's retry goes through.
 */
final class Vision
{
    public const string SETTING = 'ai-console-vision';

    /** The line after a tool answer's image markers when the model does not see them. */
    public const string SHOWN_LINE = '(The console shows these images to the user.)';

    /** The line after a tool answer's image markers when they are attached for the model. */
    public const string SEEN_LINE = '(The console shows these images to the user and attaches them for you to look at in your next step.)';

    /** Drivers that are never sent images: no image input (DeepSeek), no user turn after tool results (Mistral). */
    public const array BLIND_DRIVERS = ['deepseek', 'mistral'];

    /** Images attached to one step, at most. */
    public const int MAX_IMAGES = 3;

    /** The largest image attached, in bytes. */
    public const int MAX_BYTES = 5 * 1024 * 1024;

    /** How long a model that refused an image step is sent none. */
    public const int REFUSAL_SECONDS = 86400;

    private const string REFUSED = 'ai-console:vision-refused:';

    /** The worker's recent steps that carried images: "<invocation>:<step>" => the model's refusal key. */
    private const int REMEMBERED_STEPS = 50;

    /** @var array<string, string> */
    private array $attached = [];

    public function __construct(private readonly PanelSettings $settings, private readonly ConsoleProvider $provider) {}

    /** The setting: the panel's `ai-console-vision`, else the config. */
    public function enabled(): bool
    {
        try {
            $stored = $this->settings->get(self::SETTING);
        } catch (Throwable) {
            // No settings table yet (a fresh install migrating): the config applies.
            $stored = null;
        }
        $stored = $stored === null ? null : filter_var(trim($stored), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        return $stored ?? Settings::bool('vision', true);
    }

    /** Whether the console's model (or the named one) is sent the images its tools answer with. */
    public function seesImages(?string $model = null): bool
    {
        if (! $this->enabled()) {
            return false;
        }
        $driver = $this->provider->driver();
        if ($driver === null || in_array($driver, self::BLIND_DRIVERS, true)) {
            return false;
        }

        return ! Cache::has($this->refusalKey($driver, $model ?? $this->provider->model()));
    }

    /** The line after a tool answer's image markers, for the model. */
    public function imagesLine(): string
    {
        return $this->seesImages() ? self::SEEN_LINE : self::SHOWN_LINE;
    }

    /** Remember that this step of a run carries images, to read its failure ({@see self::stepFailed()}). */
    public function attached(?string $invocationId, int $step, string $model): void
    {
        if ($invocationId === null) {
            return;
        }
        $this->attached[$invocationId.':'.$step] = $this->refusalKey($this->provider->driver() ?? '', $model);
        if (count($this->attached) > self::REMEMBERED_STEPS) {
            array_shift($this->attached);
        }
    }

    /**
     * laravel/ai's `StepFailed`: a console step that carried images and that
     * the provider refused (not a rate limit, an outage or a key problem)
     * stops the images for that model.
     */
    public function stepFailed(StepFailed $event): void
    {
        $key = $this->attached[$event->invocationId.':'.$event->stepNumber] ?? null;
        if ($key === null || ! $event->agent instanceof ConsoleAgent || self::transient($event->exception)) {
            return;
        }

        Cache::put($key, true, self::REFUSAL_SECONDS);
        Log::warning('AI Console: the model refused a step with tool images; images are not sent to it for a day.', [
            'model' => $event->model,
            'error' => $event->exception->getMessage(),
        ]);
    }

    private function refusalKey(string $driver, ?string $model): string
    {
        return self::REFUSED.sha1($driver.'|'.($model ?? ''));
    }

    private static function transient(Throwable $e): bool
    {
        return $e instanceof RateLimitedException
            || $e instanceof ProviderOverloadedException
            || $e instanceof ProviderConnectionException
            || $e instanceof InsufficientCreditsException
            || $e instanceof InvalidApiKeyException;
    }
}
