<?php

namespace Tests\Feature\Docs;

use Tests\TestCase;

/**
 * Every `defaultEngineId()` call in the packages and
 * the host app is a decision – in Multi the default Engine is only the panel's
 * own Engine, so a site that should reach a project's, a service's or a
 * token's Engine must not ask for it. The list pins each file's calls with
 * the reason it stays; a new call (or a file that drops one) fails until the
 * list says why.
 */
final class DefaultEngineCallSitesTest extends TestCase
{
    use PaidPackages;

    /**
     * Path (from `src/`) => [calls, reason].
     *
     * @var array<string, array{0: int, 1: string}>
     */
    private const array SITES = [
        // admin-area-controller
        'packages/admin-area-controller/src/Backups/EngineBackupContainers.php' => [1, 'The connection test asks the default Engine first, then every other.'],
        'packages/admin-area-controller/src/Http/Controllers/Backups/BackupContainerController.php' => [1, "A container's home Engine container is on the default Engine; the others follow."],
        'packages/admin-area-controller/src/Projects/TemplateStore.php' => [1, "A new template store's home Engine container is on the default Engine; every other Engine gets it at the same place."],
        'packages/admin-area-controller/src/Backups/AdoptFreeBackupStore.php' => [1, "A Free install has one Engine, the panel's own, so the Free store it keeps after an upgrade is there."],
        'packages/admin-area-controller/src/Jobs/SyncBackupSchedules.php' => [1, "A plan's local backups folder is a store on the panel's own Engine (single server only)."],
        'packages/admin-area-controller/src/Http/Controllers/Plans/PlanController.php' => [1, "A plan save checks its local backups folder on the panel's own Engine (single server only)."],
        'packages/admin-area-controller/src/Http/Controllers/Plans/PlanBackupStoreController.php' => [1, "The plan editor's hint names the panel's own Engine's default store; the SPA asks only on single server."],
        'packages/admin-area-controller/src/Tasks/EngineTasks.php' => [1, "A bare task id is the default Engine's (Pro's contract)."],
        'packages/admin-area-controller/src/Http/Presenters/TaskPresenter.php' => [1, 'The fallback for a task without its engine_id.'],
        'packages/admin-area-controller/src/Settings/AdminAreaAddressMove.php' => [1, "It routes the panel's own project, on the panel's own Engine."],
        'packages/admin-area-controller/src/Http/Controllers/Wizard/WizardStepsController.php' => [1, "The server step names the panel's own Engine."],
        'packages/admin-area-controller/src/Http/Controllers/Wizard/WizardController.php' => [1, "The finished wizard names the panel's own Engine after the company (single server only)."],
        'packages/admin-area-controller/src/Engines/SingleEngineRegistry.php' => [2, "Pro's registry: one Engine."],
        'packages/admin-area-controller/src/Console/TelemetryHourlyCommand.php' => [1, "Telemetry reports the panel's own Engine (still open)."],
        'packages/admin-area-controller/src/Servers/EngineVersionCheck.php' => [1, "The servers list's newest Engine release is the Hub's, as the panel's own Engine reads it; each server's own check asks its Engine."],
        'packages/admin-area-controller/src/ServerApi/ServerEngines.php' => [1, "The engine-mcp-url override names the panel's own Engine's MCP server, for the admin API's server tools; every other call names its server's Engine."],
        // client-area
        'packages/client-area/src/Mcp/McpTokenService.php' => [1, 'The adoption of an Engine token names the default Engine when none is given.'],
        'packages/client-area/src/Http/Controllers/Mcp/McpProxyController.php' => [1, "The engine-mcp-url override names the panel's own Engine's MCP server."],
        'packages/client-area/src/Hosting/ProxyRuleService.php' => [5, 'Left for later: the Engines of a service.'],
        'packages/client-area/src/Http/Controllers/Hosting/HostingInfoController.php' => [1, 'Left for later: the server metrics of the single-server hosting pages.'],
        'packages/client-area/src/Projects/WordPressImportService.php' => [1, "Left for later: the import's connection test on the Engine that runs the import."],
        'packages/client-area/src/Projects/OnboardingService.php' => [1, 'Left for later: the git source probes, tied to no project.'],
        'packages/client-area/src/Support/SelfProject.php' => [1, "The panel's token is held by its own project, on the panel's own Engine."],
        'packages/client-area/src/Settings/PanelAddressMove.php' => [1, "It moves the panel's own project, on the panel's own Engine."],
        'packages/client-area/src/Tasks/ProjectTaskList.php' => [1, "A task log's row id without an Engine is the only Engine's; with several the row always names its Engine."],
        'packages/client-area/src/Hosting/DomainProbe.php' => [1, 'A probe without an owner, which no route reaches.'],
        'packages/client-area/src/UserApi/Keys/ClientAreaKeyPolicy.php' => [1, "A key's call on no project is logged under the default Engine, as the log needs one."],
        'packages/client-area/src/Hub/HubServer.php' => [1, "The Hub report's server is the single-server panel's own Engine (Community, Pro and Business; Multi sends no report)."],
        'packages/client-area/src/UserApi/Tools/AccountEngineTool.php' => [1, 'A server tool runs only on a single-user panel, whose server is its one Engine.'],
        // community: installed by the Community deployment only, one Engine
        'packages/community/src/Backups/BackupStoreManager.php' => [1, 'Community only: one Engine.'],
        'packages/community/src/Settings/SitesBaseDomain.php' => [1, 'Community only: one Engine (the sites base domain).'],
        'packages/community/src/Jobs/ApplyNewProjectBackupSchedules.php' => [1, 'Community only: one Engine.'],
        'packages/community/src/Jobs/DiscardUnusedBackupStores.php' => [1, 'Community only: one Engine.'],
        'packages/community/src/Tasks/EngineTaskList.php' => [2, 'Community only: one Engine (the list and a task\'s log).'],
        // edition-multi
        'packages/edition-multi/src/Engines/LicensedEngineResolver.php' => [1, 'The resolver contract itself: it hands the call to the single- or many-Engine resolver the licence gives (PA-471 M1).'],
        'packages/edition-multi/src/Engines/MultiEngineRegistry.php' => [1, 'Placement: the default server of a plan of no group, only when it passes the same capacity, maintenance and health checks.'],
    ];

    public function test_every_default_engine_call_is_decided(): void
    {
        $root = dirname(base_path());
        $found = [];
        foreach ([...glob($root.'/packages/*/src') ?: [], base_path('app')] as $directory) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (! $file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                    continue;
                }
                $source = (string) file_get_contents($file->getPathname());
                $calls = substr_count($source, 'defaultEngineId()') - substr_count($source, 'function defaultEngineId()');
                if ($calls > 0) {
                    $found[substr($file->getPathname(), strlen($root) + 1)] = $calls;
                }
            }
        }
        ksort($found);

        $expected = array_map(static fn (array $site): int => $site[0], self::withoutMissingPaidPackages(self::SITES));
        ksort($expected);

        $this->assertSame($expected, $found, 'A defaultEngineId() call was added or removed: decide whether Multi needs the right Engine there and record it here.');
    }
}
