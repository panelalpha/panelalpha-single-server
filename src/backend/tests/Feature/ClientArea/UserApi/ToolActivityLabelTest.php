<?php

namespace Tests\Feature\ClientArea\UserApi;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCatalogue;
use PanelAlpha\ClientArea\UserApi\Tools\ProjectToolRoutes;
use Tests\TestCase;

/**
 * Project Logs name each project tool run instead of "User Instance Tool".
 *
 * Every project tool with a route of its own logs one action,
 * `user.instance.tool`, with the tool's name as payload `tool`
 * ({@see ProjectToolRoutes::ACTIVITY}); server tools log `user.server.tool`.
 * The Client Area shows `activityLog.toolAction.<tool>` for such a row, then
 * the generic `activityLog.action.<action>`
 * (src/frontend/client-area/src/entities/project/ui/logs/instance-log.ts,
 * `actionName`). Without these keys the chip read "User Instance Tool".
 *
 * Only writes are logged (LogActivity::MUTATING), so a label is needed for
 * every project tool whose method is not GET. The bundle is shared by every
 * edition and an edition adds or withdraws tools (Community withdraws the CDN
 * ones, CommunityServiceProvider::boot), so it may hold labels for tools
 * this edition does not have.
 */
class ToolActivityLabelTest extends TestCase
{
    /** @var array<string, mixed>|null */
    private ?array $bundle = null;

    public function test_the_generic_tool_actions_have_a_label(): void
    {
        $actions = $this->group('action');

        $this->assertSame('Ran Project Tool', $actions[ProjectToolRoutes::ACTIVITY] ?? null);
        $this->assertSame('Ran Server Tool', $actions[ProjectToolRoutes::SERVER_ACTIVITY] ?? null);
    }

    public function test_every_logged_project_tool_has_a_label(): void
    {
        $labels = $this->group('toolAction');
        $logged = $this->loggedProjectTools();

        $this->assertNotEmpty($logged);
        $this->assertContains('ssh_run', $logged);
        $this->assertContains('task_cancel', $logged);

        $missing = array_values(array_filter($logged, static fn (string $name): bool => ! is_string($labels[$name] ?? null) || $labels[$name] === ''));
        $this->assertSame([], $missing, 'Add activityLog.toolAction.<name> to clientarea/translation.json');
    }

    /**
     * @return list<string>
     */
    private function loggedProjectTools(): array
    {
        $names = [];
        foreach (app(McpToolCatalogue::class)->classes() as $class) {
            if (is_subclass_of($class, AccountEngineTool::class)
                || ProjectToolRoutes::uriOf($class) === null
                || $class::METHOD === 'GET'
            ) {
                continue;
            }
            $names[] = $class::NAME;
        }
        sort($names);

        return $names;
    }

    /**
     * @return array<string, mixed>
     */
    private function group(string $name): array
    {
        if ($this->bundle === null) {
            // CA: src/frontend/client-area/src/app/i18n.ts:59 (`axios.get(`${apiUrl}/${lang}/translation.json`)`)
            $response = $this->getJson('/api/en/translation.json');
            $response->assertOk();
            $decoded = $response->json();
            $this->bundle = is_array($decoded) ? $decoded : [];
        }
        $activityLog = $this->bundle['activityLog'] ?? null;
        $group = is_array($activityLog) ? ($activityLog[$name] ?? null) : null;

        return is_array($group) ? $group : [];
    }
}
