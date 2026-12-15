<?php

namespace Tests\Feature\ClientArea;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PanelAlpha\ClientArea\Projects\RunState;
use Tests\TestCase;

/**
 * A host without a public address gets a name that resolves on its own
 * network only. The Engine finishes the deploy as partial with a warning
 * (`Lib/Domains/PublicUrl.php`, code `public_url_unresolvable`) while the app
 * answers, so the project keeps its status and the deploy warning stays in
 * `details`, as for a certificate browsers refuse.
 */
class ProjectPublicUrlWarningTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const string UNRESOLVABLE = "The application is deployed but not reachable from the internet: app1.10-0-0-5.panelalpha.direct resolves to this host's private address, so it answers on this network only. Point a domain you control at this host, or redeploy once a public name can be allocated.";

    /**
     * @return array<string, array{0: list<mixed>}>
     */
    public static function publicUrlWarnings(): array
    {
        return [
            'a finding' => [[
                ['code' => 'public_url_unresolvable', 'message' => self::UNRESOLVABLE, 'facts' => ['resolves_on' => 'private_network']],
            ]],
            'a sentence from an Engine that stored no codes' => [[self::UNRESOLVABLE]],
            'beside a refused certificate' => [[
                ['code' => 'public_url_unresolvable', 'message' => self::UNRESOLVABLE],
                ['code' => 'certificate_refused', 'message' => 'https://app1.10-0-0-5.panelalpha.direct is served a certificate browsers will refuse (self_signed).'],
            ]],
        ];
    }

    /**
     * @param  list<mixed>  $warnings
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('publicUrlWarnings')]
    public function test_a_name_only_this_network_resolves_does_not_make_a_project_run_with_errors(array $warnings): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'app1', ['details' => [
            'template' => 'dind',
            'deployment_status' => 'partial',
            'deployment_warnings' => $warnings,
        ]]);

        $this->assertSame('active', RunState::displayStatus($application));
        $this->assertSame([], RunState::warnings($application));
    }

    public function test_a_fault_beside_it_still_runs_with_errors_and_lists_only_the_fault(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'app2', ['details' => [
            'template' => 'dind',
            'deployment_status' => 'partial',
            'deployment_warnings' => [
                ['code' => 'app_not_answering', 'message' => 'The application started but did not answer on any port it publishes.'],
                ['code' => 'public_url_unresolvable', 'message' => self::UNRESOLVABLE],
            ],
        ]]);

        $this->assertSame(RunState::RUNNING_WITH_ERRORS, RunState::displayStatus($application));
        $this->assertSame(['The application started but did not answer on any port it publishes.'], RunState::warnings($application));
    }
}
