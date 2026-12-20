<?php

namespace PanelAlpha\AiConsole\Support;

use Laravel\Ai\AiManager;
use PanelAlpha\AiConsole\PanelAlphaAi\PanelAlphaAi;
use PanelAlpha\AiConsole\PanelAlphaAi\PanelAlphaAiException;
use PanelAlpha\ClientArea\Contracts\PanelSettings;
use Throwable;

/**
 * The model the console talks to, as one laravel/ai provider named
 * `ai-console` (written into `ai.providers` before each turn, so the host's
 * own providers stay as they are and a changed setting reaches a running
 * queue worker).
 *
 * Each value comes from the panel settings (`ai-console-driver`, `-url`,
 * `-model`, `-compaction-model` and the encrypted `-api-key`), else from
 * `ai-console.provider.*` (the `AI_CONSOLE_*` env names).
 *
 * The driver `panelalpha` is the free PanelAlpha AI ({@see PanelAlphaAi}): the
 * key and the gateway URL are the ones the PanelAlpha Hub issued, sent with
 * the OpenAI-compatible driver, and the model is one the Hub offers.
 */
final class ConsoleProvider
{
    /** Panel setting names, by `ai-console.provider` key. */
    public const SETTINGS = [
        'driver' => 'ai-console-driver',
        'url' => 'ai-console-url',
        'key' => 'ai-console-api-key',
        'model' => 'ai-console-model',
        'compaction_model' => 'ai-console-compaction-model',
    ];

    /** The panel setting of the model's context window (tokens), and of the share of it at which compaction starts. */
    public const CONTEXT_WINDOW_SETTING = 'ai-console-context-window';

    public const THRESHOLD_SETTING = 'ai-console-compaction-threshold';

    /** The context windows and compaction thresholds the console accepts. */
    public const MIN_CONTEXT_WINDOW = 4096;

    public const MAX_CONTEXT_WINDOW = 2000000;

    public const MIN_THRESHOLD = 0.1;

    public const MAX_THRESHOLD = 0.95;

    /**
     * The free PanelAlpha AI's caps when the Hub names none: an agent turn
     * makes up to `max_steps` requests, each up to `max_tokens` long.
     */
    public const FREE_MAX_TOKENS = 4096;

    public const FREE_MAX_STEPS = 40;

    /** The laravel/ai provider name the console registers. */
    public const NAME = 'ai-console';

    /** The laravel/ai drivers the console offers. */
    public const DRIVERS = [
        'anthropic', 'openai', 'openai-compatible', 'gemini', 'mistral', 'ollama',
        'openrouter', 'deepseek', 'xai', 'groq', 'azure',
    ];

    /** The free PanelAlpha AI: not a laravel/ai driver, the console's own name for a Hub-issued key. */
    public const FREE = PanelAlphaAi::DRIVER;

    /** Drivers that run without an API key. */
    public const KEYLESS = ['ollama'];

    /** Drivers that need a base URL. */
    private const NEEDS_URL = ['openai-compatible', 'azure'];

    /**
     * Drivers the Settings page asks a base URL for: the ones that need it,
     * and Ollama, whose default (`http://localhost:11434`) inside the panel's
     * container is the container itself. The env (`AI_CONSOLE_URL`) may still
     * leave Ollama's to that default.
     */
    public const URL_REQUIRED = ['openai-compatible', 'ollama', 'azure'];

    public function __construct(
        private readonly PanelSettings $settings,
        private readonly PanelAlphaAi $free,
    ) {}

    /**
     * The drivers the Settings page offers: the free PanelAlpha AI first where
     * the panel can be paired with the Hub.
     *
     * @return list<string>
     */
    public function drivers(): array
    {
        return $this->free->available() ? [self::FREE, ...self::DRIVERS] : self::DRIVERS;
    }

    /** Whether the free PanelAlpha AI is the chosen provider. */
    public function free(): bool
    {
        return $this->driver() === self::FREE;
    }

    /** Write the provider into laravel/ai's config and drop a provider it built from older values. */
    public function apply(): void
    {
        if ($this->free()) {
            // The Hub rotates the key: a worker starting a turn or a compaction long after it was queued renews it first.
            try {
                $this->free->ensure();
            } catch (PanelAlphaAiException) {
                // The stored key (if any) is sent; the gateway's refusal is the turn's error.
            }
        }
        config(['ai.providers.'.self::NAME => $this->providerConfig()]);
        app(AiManager::class)->forgetInstance(self::NAME);
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function driver(): ?string
    {
        $driver = $this->string('driver');
        if ($driver === self::FREE) {
            return $this->free->available() ? $driver : null;
        }

        return $driver !== null && in_array($driver, self::DRIVERS, true) ? $driver : null;
    }

    public function model(): ?string
    {
        return $this->free() ? $this->free->model($this->string('model')) : $this->string('model');
    }

    public function compactionModel(): ?string
    {
        if ($this->free()) {
            return $this->free->model($this->string('compaction_model') ?? $this->free->stored()?->compactionModel);
        }

        return $this->string('compaction_model') ?? $this->model();
    }

    /**
     * Whether a turn can run: a known driver, a model, and its key and URL.
     * The free PanelAlpha AI needs the pairing and the accepted terms; its key
     * is fetched before the turn ({@see PanelAlphaAi::ensure()}).
     */
    public function configured(): bool
    {
        $driver = $this->driver();
        if ($driver === self::FREE) {
            return $this->free->paired() && $this->free->termsAccepted();
        }
        if ($driver === null || $this->model() === null) {
            return false;
        }
        if (! in_array($driver, self::KEYLESS, true) && $this->string('key') === null) {
            return false;
        }

        return ! in_array($driver, self::NEEDS_URL, true) || $this->string('url') !== null;
    }

    /**
     * The `ai.providers.ai-console` entry for laravel/ai.
     *
     * @return array<string, mixed>
     */
    public function providerConfig(): array
    {
        if ($this->free()) {
            return $this->freeConfig();
        }

        $config = ['driver' => $this->driver() ?? 'openai', 'key' => $this->string('key') ?? ''];
        $model = $this->model();
        if ($model !== null) {
            // The SDK's own helper agents (the conversation title) ask for the
            // cheapest model; the console has one model unless told otherwise.
            $config['models'] = ['text' => [
                'default' => $model,
                'cheapest' => $this->compactionModel() ?? $model,
                'smartest' => $model,
            ]];
        }
        $url = $this->string('url');
        if ($url !== null) {
            $config['url'] = rtrim($url, '/');
        }
        if ($config['driver'] === 'openai-compatible') {
            // Without it a gateway streams no usage, and compaction never sees
            // how full the context is (laravel/ai sends it only when configured).
            $config['stream_options'] = ['include_usage' => true];
        }

        return $config;
    }

    /**
     * The free PanelAlpha AI as an OpenAI-compatible provider: the Hub's
     * gateway and key (empty until fetched: the gateway then refuses it).
     *
     * @return array<string, mixed>
     */
    private function freeConfig(): array
    {
        $stored = $this->free->stored();
        $model = $this->model();
        $config = [
            'driver' => 'openai-compatible',
            'key' => $this->free->key() ?? '',
            'url' => $stored->baseUrl ?? '',
            'stream_options' => ['include_usage' => true],
        ];
        if ($model !== null) {
            $config['models'] = ['text' => [
                'default' => $model,
                'cheapest' => $this->compactionModel() ?? $model,
                'smartest' => $model,
            ]];
        }

        return $config;
    }

    /**
     * What the console may show about the provider: never the key.
     *
     * `context_window` and `compaction_threshold` are the panel settings
     * (null: the env value applies, see the page's `compaction`).
     *
     * `has_saved_key` is the own provider's key stored in the panel, also
     * while the free PanelAlpha AI is chosen: the page offers to remove it.
     *
     * @return array{driver: string|null, model: string|null, compaction_model: string|null, url: string|null, has_key: bool, has_saved_key: bool, configured: bool, context_window: int|null, compaction_threshold: float|null}
     */
    public function describe(): array
    {
        return [
            'driver' => $this->driver(),
            'model' => $this->model(),
            'compaction_model' => $this->string('compaction_model'),
            'url' => $this->url(),
            'has_key' => $this->hasKey(),
            'has_saved_key' => $this->hasSavedKey(),
            'configured' => $this->configured(),
            'context_window' => $this->storedContextWindow(),
            'compaction_threshold' => $this->storedThreshold(),
        ];
    }

    /** The stored base URL, or null (the driver's default applies); the Hub's gateway for the free PanelAlpha AI. */
    public function url(): ?string
    {
        return $this->free() ? $this->free->stored()?->baseUrl : $this->string('url');
    }

    /** The stored API key (never shown, only sent to the provider); the Hub's key for the free PanelAlpha AI. */
    public function key(): ?string
    {
        return $this->free() ? $this->free->key() : $this->string('key');
    }

    /**
     * The model's context window in tokens: the panel setting
     * (`ai-console-context-window`), else `ai-console.compaction.context_window`
     * (`AI_CONSOLE_CONTEXT_WINDOW`).
     */
    public function contextWindow(): int
    {
        // The free PanelAlpha AI's model is the Hub's: its window, not one typed for another model.
        $stored = $this->free() ? $this->free->contextWindow($this->model()) : $this->storedContextWindow();

        return $stored ?? max(1, Settings::int('compaction.context_window', 128000));
    }

    /** The share of the context window at which compaction starts: the panel setting, else the env. */
    public function compactionThreshold(): float
    {
        return $this->storedThreshold() ?? Settings::float('compaction.threshold', 0.75);
    }

    /** The panel setting of the context window, when it holds an accepted value. */
    public function storedContextWindow(): ?int
    {
        $value = $this->setting(self::CONTEXT_WINDOW_SETTING);
        if ($value === null || preg_match('/^\d+$/', $value) !== 1) {
            return null;
        }
        $window = (int) $value;

        return $window >= self::MIN_CONTEXT_WINDOW && $window <= self::MAX_CONTEXT_WINDOW ? $window : null;
    }

    /** The panel setting of the compaction threshold, when it holds an accepted value. */
    public function storedThreshold(): ?float
    {
        $value = $this->setting(self::THRESHOLD_SETTING);
        if ($value === null || ! is_numeric($value)) {
            return null;
        }
        $ratio = (float) $value;

        return $ratio >= self::MIN_THRESHOLD && $ratio <= self::MAX_THRESHOLD ? $ratio : null;
    }

    /** Whether the API key is set (it is never shown). */
    public function hasKey(): bool
    {
        return $this->key() !== null;
    }

    /** Whether the own provider's API key is stored in the panel (not the env's, not the Hub's). */
    public function hasSavedKey(): bool
    {
        return $this->setting(self::SETTINGS['key']) !== null;
    }

    /**
     * The longest answer one model request may give: `ai-console.max_tokens`
     * (`AI_CONSOLE_MAX_TOKENS`), and for the free PanelAlpha AI at most the
     * Hub's `max_output_tokens` (else FREE_MAX_TOKENS). Null: the provider's own.
     */
    public function maxTokens(): ?int
    {
        $configured = Settings::int('max_tokens', 0);
        $configured = $configured > 0 ? $configured : null;
        if (! $this->free()) {
            return $configured;
        }
        $hub = $this->free->limit('max_output_tokens') ?? self::FREE_MAX_TOKENS;

        return $configured !== null ? min($configured, $hub) : $hub;
    }

    /**
     * The model round trips a turn may take: `ai-console.max_steps`, and for
     * the free PanelAlpha AI at most the Hub's `max_steps` (else FREE_MAX_STEPS).
     */
    public function maxSteps(): int
    {
        $configured = max(1, Settings::int('max_steps', 100));

        return $this->free() ? min($configured, $this->free->limit('max_steps') ?? self::FREE_MAX_STEPS) : $configured;
    }

    private function string(string $key): ?string
    {
        $setting = self::SETTINGS[$key] ?? null;
        $value = $setting === null ? null : $this->setting($setting);

        return $value ?? Settings::asString(config('ai-console.provider.'.$key));
    }

    private function setting(string $name): ?string
    {
        try {
            return Settings::asString($this->settings->get($name));
        } catch (Throwable) {
            // No settings table yet (a fresh install migrating): the env applies.
            return null;
        }
    }
}
