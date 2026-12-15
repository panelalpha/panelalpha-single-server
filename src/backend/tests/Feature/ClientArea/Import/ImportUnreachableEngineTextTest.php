<?php

namespace Tests\Feature\ClientArea\Import;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Models\WordPressImport;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * An import the Engine refuses because the source site cannot reach it
 * (`engine_address_private`): its text tells an operator to change the
 * Engine's IPv4, NAT map or EGRESS_ALLOW_PRIVATE, with the private address;
 * that text is for the operator, not the client's import card.
 */
class ImportUnreachableEngineTextTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private static function engineText(): string
    {
        $address = TestNetwork::private(22);

        return "This engine's IPv4 address {$address} is not a public address, so the source site cannot send the "
            ."transfer to it. Set the engine's public IPv4 address as its default IPv4, or map the default IPv4 to it "
            .'in the IPv4 NAT map, before importing. When the source site is on the same private network, allow '
            ."private addresses with EGRESS_ALLOW_PRIVATE and also list {$address} in allowed_destinations.";
    }

    public function test_the_client_reads_one_plain_sentence_instead_of_the_operator_text(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1');
        // The start job's failure: StartWordPressImportJob::fail() keeps the Engine's refusal in `error`.
        WordPressImport::query()->create([
            'application_id' => $application->id,
            'method' => WordPressImport::METHOD_WP_ADMIN,
            'source_url' => 'https://blog.example.org',
            'status' => WordPressImport::FAILED,
            'error' => self::engineText(),
        ]);

        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        $this->actingAs($user)->getJson("/api/projects/{$application->id}")
            ->assertOk()
        // CA reads: src/frontend/client-area/src/entities/project/instance-resource.ts:338
            ->assertJsonPath('data.import_details.message', 'The site could not be imported: this server cannot receive it from the source site. Please contact your hosting provider.')
            ->assertDontSee('EGRESS_ALLOW_PRIVATE')
            ->assertDontSee(TestNetwork::private(22));
    }
}
