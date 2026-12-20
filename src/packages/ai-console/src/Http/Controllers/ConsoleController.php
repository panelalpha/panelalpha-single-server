<?php

namespace PanelAlpha\AiConsole\Http\Controllers;

use Illuminate\Contracts\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use PanelAlpha\AiConsole\Conversations;
use PanelAlpha\AiConsole\Models\ConsolePreference;
use PanelAlpha\AiConsole\Support\ConsoleConfiguration;
use PanelAlpha\ClientArea\Access\SingleUserMode;
use PanelAlpha\ClientArea\Contracts\PanelUser;

/**
 * The console's state for the page (`GET /api/ai-console`), its model
 * settings (`PUT /api/ai-console/settings`, the stored API key removed with
 * `DELETE /api/ai-console/settings/key`) and the signed-in user's own
 * preferences (`PUT /api/ai-console/preferences`), and the skill updates from
 * PanelAlpha's GitHub repository (`PUT /api/ai-console/skills`, `POST
 * /api/ai-console/skills/sync`). The model settings and the skill updates are
 * the server's, so only a single-user panel (Community, where the user owns
 * the server) changes them here; a multi-user panel sets them in its Admin
 * Area (Settings > AI Console, through {@see ConsoleConfiguration}), with
 * `settings:set ai-console-*` or the env.
 *
 * The free PanelAlpha AI's spend is `GET /api/ai-console/panelalpha/usage`.
 */
final class ConsoleController extends Controller
{
    public function __construct(
        private readonly ConsoleConfiguration $configuration,
        private readonly Container $container,
    ) {}

    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->state($this->user($request))]);
    }

    /** The user's own preferences: `auto_approve` runs every tool call without an approval card. */
    public function updatePreferences(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $request->validate(['auto_approve' => ['required', 'boolean']]);

        ConsolePreference::setAutoApprove(Conversations::userId($user), $request->boolean('auto_approve'));

        return response()->json(['data' => $this->preferences($user)]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $this->assertCanConfigure();
        $this->configuration->update($request);

        return response()->json(['data' => $this->state($user)]);
    }

    /** Remove key ({@see ConsoleConfiguration::forgetKey()}). */
    public function forgetKey(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $this->assertCanConfigure();
        $this->configuration->forgetKey();

        return response()->json(['data' => $this->state($user)]);
    }

    /**
     * The models the provider lists ({@see ConsoleConfiguration::models()}).
     */
    public function models(Request $request): JsonResponse
    {
        $this->user($request);
        $this->assertCanConfigure();

        return $this->configuration->models($request);
    }

    /**
     * The free PanelAlpha AI's spend this period
     * ({@see ConsoleConfiguration::usage()}): the account's budget, so only
     * where the user sets the model.
     */
    public function freeUsage(Request $request): JsonResponse
    {
        $this->user($request);
        $this->assertCanConfigure();

        return $this->configuration->usage();
    }

    /** The switch "Get skill updates from PanelAlpha" (`ai-console-skills-remote`). */
    public function updateSkills(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $this->assertCanConfigure();
        $this->configuration->updateSkills($request);

        return response()->json(['data' => $this->state($user)]);
    }

    /**
     * Check for skill updates now (Settings > AI Console > Check for updates),
     * {@see ConsoleConfiguration::syncSkills()}.
     */
    public function syncSkills(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $this->assertCanConfigure();
        $result = $this->configuration->syncSkills();

        return response()->json(['data' => $this->state($user), 'result' => $result->toArray()]);
    }

    private function assertCanConfigure(): void
    {
        abort_unless(SingleUserMode::active($this->container), 403, 'The AI Console model is set by the server administrator.');
    }

    /**
     * @return array<string, mixed>
     */
    private function state(PanelUser $user): array
    {
        return [
            ...$this->configuration->state(),
            'can_configure' => SingleUserMode::active($this->container),
            'preferences' => $this->preferences($user),
        ];
    }

    /**
     * @return array{auto_approve: bool}
     */
    private function preferences(PanelUser $user): array
    {
        return ['auto_approve' => ConsolePreference::autoApprove(Conversations::userId($user))];
    }

    private function user(Request $request): PanelUser
    {
        $user = $request->user();
        abort_unless($user instanceof PanelUser, 401);

        return $user;
    }
}
