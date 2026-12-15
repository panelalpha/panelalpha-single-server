<?php

namespace PanelAlpha\AiConsole\Support;

use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use PanelAlpha\AiConsole\Compaction\ConversationCompactor;
use PanelAlpha\AiConsole\PanelAlphaAi\PanelAlphaAi;
use PanelAlpha\AiConsole\PanelAlphaAi\PanelAlphaAiException;
use PanelAlpha\AiConsole\Skills\RemoteSkills;
use PanelAlpha\AiConsole\Skills\SkillSources;
use PanelAlpha\AiConsole\Skills\SkillsSync;
use PanelAlpha\AiConsole\Skills\SyncResult;
use PanelAlpha\AiConsole\Vision\Vision;
use PanelAlpha\ClientArea\Contracts\PanelSettings;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * The console's server settings: the switch, the model, compaction, vision
 * and the skill updates. A single-user panel changes them in the Client
 * Area's Settings > AI Console (`/api/ai-console/*`), a multi-user one in its
 * Admin Area's (`/api/admin/settings/ai-console/*`); both pages send the same
 * requests and read the same state, and the caller decides who may.
 *
 * The free PanelAlpha AI (`driver: panelalpha`, {@see PanelAlphaAi}) is
 * offered in both wherever the product binds the Hub package: it takes no URL
 * or key, saving it accepts its terms (`accept_terms`) and fetches the key
 * from the Hub, and {@see usage()} is its spend this period.
 */
final class ConsoleConfiguration
{
    public function __construct(
        private readonly ConsoleProvider $provider,
        private readonly PanelSettings $settings,
        private readonly Container $container,
        private readonly RemoteSkills $remoteSkills,
        private readonly SkillSources $skillSources,
        private readonly ConsoleSwitch $switch,
        private readonly PanelAlphaAi $free,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function state(): array
    {
        return [
            'enabled' => $this->switch->enabled(),
            'provider' => $this->provider->describe(),
            'drivers' => $this->provider->drivers(),
            // The free PanelAlpha AI: whether this panel can have it (the product pairs with the Hub), the pairing, its terms, models and limits.
            'panelalpha' => $this->free->describe(),
            // What the Settings page asks for each driver: a base URL first, no API key.
            'url_required' => ConsoleProvider::URL_REQUIRED,
            'keyless' => ConsoleProvider::KEYLESS,
            // Whether the model is sent the images its tools answer with (`ai-console-vision`, else `AI_CONSOLE_VISION`).
            'vision' => $this->container->make(Vision::class)->enabled(),
            // The values in effect: the panel settings (`provider.context_window`, `provider.compaction_threshold`), else the env.
            'compaction' => [
                'enabled' => ConversationCompactor::enabled(),
                'context_window' => ConversationCompactor::window(),
                'threshold' => ConversationCompactor::threshold(),
                'compact_at' => ConversationCompactor::limit(),
            ],
            'approvals' => ConsoleApprovals::mode(),
            // Each with its source: built-in, panelalpha (the GitHub sync) or custom (the operator's own).
            'skills' => $this->skillSources->list(),
            'skill_updates' => $this->remoteSkills->describe(),
        ];
    }

    /**
     * Save the model settings. `enabled` (the console's switch) is taken only
     * where the caller allows it: the Admin Area's page has it, the Client
     * Area's does not.
     */
    public function update(Request $request, bool $withSwitch = false): void
    {
        $free = $request->input('driver') === ConsoleProvider::FREE;
        $request->validate([
            ...($withSwitch ? ['enabled' => ['sometimes', 'boolean']] : []),
            'driver' => ['required', 'string', Rule::in($this->provider->drivers())],
            // The free PanelAlpha AI's empty model is the Hub's default.
            'model' => [Rule::requiredIf(! $free), 'nullable', 'string', 'max:200'],
            'accept_terms' => ['sometimes', 'boolean'],
            'compaction_model' => ['nullable', 'string', 'max:200'],
            // The Settings page asks it first for these drivers (`ConsoleProvider::URL_REQUIRED`).
            'url' => [Rule::requiredIf(in_array($request->input('driver'), ConsoleProvider::URL_REQUIRED, true)), 'nullable', 'url:http,https', 'max:500'],
            'api_key' => ['nullable', 'string', 'max:500'],
            // Absent: unchanged; empty: back to the server's default (`AI_CONSOLE_CONTEXT_WINDOW`).
            'context_window' => ['nullable', 'integer', 'min:'.ConsoleProvider::MIN_CONTEXT_WINDOW, 'max:'.ConsoleProvider::MAX_CONTEXT_WINDOW],
            'compaction_threshold' => ['nullable', 'numeric', 'min:'.(string) ConsoleProvider::MIN_THRESHOLD, 'max:'.(string) ConsoleProvider::MAX_THRESHOLD],
            // Absent: unchanged (`ai-console-vision`, else `AI_CONSOLE_VISION`).
            'vision' => ['sometimes', 'boolean'],
        ]);

        if ($free) {
            // First, so a refusal (not paired, no terms, the Hub's) changes nothing else.
            $this->saveFree($request);
        }
        if ($withSwitch && $request->exists('enabled')) {
            $this->switch->set($request->boolean('enabled'));
        }
        if (! $free) {
            foreach (['driver', 'model', 'compaction_model', 'url'] as $key) {
                $value = $request->string($key)->trim()->toString();
                $value === '' ? $this->settings->forget(ConsoleProvider::SETTINGS[$key]) : $this->settings->set(ConsoleProvider::SETTINGS[$key], $value);
            }
            // An empty key keeps the stored one: the page never sees it.
            $key = $request->string('api_key')->trim()->toString();
            if ($key !== '') {
                $this->settings->set(ConsoleProvider::SETTINGS['key'], $key);
            }
        }
        if ($request->exists('context_window')) {
            $window = Payload::int($request->input('context_window'));
            $window === null ? $this->settings->forget(ConsoleProvider::CONTEXT_WINDOW_SETTING) : $this->settings->set(ConsoleProvider::CONTEXT_WINDOW_SETTING, (string) $window);
        }
        if ($request->exists('compaction_threshold')) {
            $request->filled('compaction_threshold')
                ? $this->settings->set(ConsoleProvider::THRESHOLD_SETTING, (string) round($request->float('compaction_threshold'), 3))
                : $this->settings->forget(ConsoleProvider::THRESHOLD_SETTING);
        }
        if ($request->exists('vision')) {
            $this->settings->set(Vision::SETTING, $request->boolean('vision') ? 'true' : 'false');
        }
    }

    /**
     * Switch to the free PanelAlpha AI: the terms (accepted now or before),
     * then the key from the Hub, then the models it offers. The own
     * provider's URL and key stay stored for a switch back.
     *
     * @throws HttpResponseException the refusal: 409 not paired or no terms, the Hub's 403, 403 on a demo panel, 422 a model the Hub does not offer
     */
    private function saveFree(Request $request): void
    {
        if ($request->boolean('accept_terms')) {
            $this->free->acceptTerms();
        }
        try {
            $this->free->ensure();
        } catch (PanelAlphaAiException $e) {
            throw new HttpResponseException(response()->json($e->body(), $e->status));
        }

        $models = [];
        foreach (['model', 'compaction_model'] as $key) {
            $model = $request->string($key)->trim()->toString();
            if ($model !== '' && ! $this->free->offers($model)) {
                throw new HttpResponseException(response()->json(['message' => 'PanelAlpha AI does not offer this model.', 'errors' => [$key => ['PanelAlpha AI does not offer this model.']]], 422));
            }
            $models[$key] = $model;
        }

        $this->settings->set(ConsoleProvider::SETTINGS['driver'], ConsoleProvider::FREE);
        foreach ($models as $key => $model) {
            $model === '' ? $this->settings->forget(ConsoleProvider::SETTINGS[$key]) : $this->settings->set(ConsoleProvider::SETTINGS[$key], $model);
        }
    }

    /**
     * What the account spent of its free PanelAlpha AI budget this period
     * (the Hub's answer, kept a minute).
     */
    public function usage(): JsonResponse
    {
        try {
            return response()->json(['data' => $this->free->usage()]);
        } catch (PanelAlphaAiException $e) {
            return response()->json($e->body(), $e->status);
        }
    }

    /**
     * The models the provider lists (`GET`: the saved settings; `POST`: the
     * driver, URL and key the Settings page holds, so they can be tried
     * before they are saved). An empty key uses the stored one, for the saved
     * driver only: a key is never sent to another provider. The key is never
     * answered back.
     */
    public function models(Request $request): JsonResponse
    {
        $data = $request->validate([
            'driver' => ['nullable', 'string', Rule::in($this->provider->drivers())],
            'url' => ['nullable', 'url:http,https', 'max:500'],
            'api_key' => ['nullable', 'string', 'max:500'],
            'refresh' => ['nullable', 'boolean'],
        ]);

        $saved = $this->provider->driver();
        $driver = Settings::asString($data['driver'] ?? null) ?? $saved;
        if ($driver === null) {
            return response()->json(['message' => 'Choose the provider first.'], 422);
        }
        if ($driver === ConsoleProvider::FREE) {
            // The Hub's list, never the gateway's: a key may reach more models than the Hub offers.
            try {
                return response()->json(['data' => $this->free->ensure()->models]);
            } catch (PanelAlphaAiException $e) {
                return response()->json($e->body(), $e->status);
            }
        }
        $url = $request->isMethod('POST') ? Settings::asString($data['url'] ?? null) : $this->provider->url();
        $key = Settings::asString($data['api_key'] ?? null) ?? ($driver === $saved ? $this->provider->key() : null);

        try {
            $list = $this->container->make(ProviderModels::class)->list($driver, $url, $key, $request->boolean('refresh'));
        } catch (ModelListException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $list]);
    }

    /** The switch "Get skill updates from PanelAlpha" (`ai-console-skills-remote`). */
    public function updateSkills(Request $request): void
    {
        $request->validate(['updates' => ['required', 'boolean']]);

        $this->remoteSkills->setEnabled($request->boolean('updates'));
    }

    /**
     * Check for skill updates now: the same sync as the hourly one. Refused
     * (422) while the updates are off; a failed sync is a result with its
     * reason, the current skills stay.
     */
    public function syncSkills(): SyncResult
    {
        if (! $this->remoteSkills->enabled()) {
            throw new HttpResponseException(response()->json(['message' => 'Turn on skill updates from PanelAlpha first.'], 422));
        }

        return $this->container->make(SkillsSync::class)->run();
    }
}
