<?php

namespace Tests\Unit\Packages\EngineClient;

use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use PanelAlpha\EngineClient\Api\DomainsApi;
use PanelAlpha\EngineClient\Contracts\EngineTransport;
use PanelAlpha\EngineClient\EngineClient;
use PanelAlpha\EngineClient\EngineConnection;
use PanelAlpha\EngineClient\EngineProject;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;
use PanelAlpha\EngineClient\Exceptions\InvalidEnginePathException;
use Tests\TestCase;

/**
 * A connection with a transport (a control-panel server of edition-multi)
 * answers without HTTP, through the same checks and error mapping as an Engine.
 */
final class EngineTransportTest extends TestCase
{
    /** @var list<array{string, string, array<string, mixed>}> */
    private array $calls = [];

    private function client(int $status = 200, mixed $body = ['data' => []]): EngineClient
    {
        $transport = new class($this->calls, $status, $body) implements EngineTransport
        {
            /** @param list<array{string, string, array<string, mixed>}> $calls */
            public function __construct(private array &$calls, private readonly int $status, private readonly mixed $body) {}

            public function handle(string $method, string $path, array $options): Response
            {
                $this->calls[] = [$method, $path, $options];

                return new Response(new PsrResponse($this->status, ['Content-Type' => 'application/json'], (string) json_encode($this->body)));
            }
        };

        return new EngineClient(new EngineConnection(7, 'https://whm.example.com:2087', '', null, 'whm', null, $transport));
    }

    public function test_calls_go_to_the_transport_and_never_over_http(): void
    {
        $domains = (new DomainsApi($this->client(body: ['data' => [['domain' => 'a.example.com']]])))
            ->domains(new EngineProject(7, 'site1'));

        $this->assertSame([['domain' => 'a.example.com']], $domains);
        $this->assertSame([['GET', 'projects/site1/domains', ['query' => []]]], $this->calls);
        Http::assertNothingSent();
    }

    public function test_a_transport_422_is_the_engine_validation_error(): void
    {
        $this->expectException(EngineValidationException::class);

        $this->client(422, ['message' => 'Not available on cPanel servers.'])->post('projects/site1/staging');
    }

    public function test_the_path_check_still_runs_before_the_transport(): void
    {
        try {
            $this->client()->get('projects/../system/info');
            $this->fail('An unsafe path must be refused.');
        } catch (InvalidEnginePathException) {
            $this->assertSame([], $this->calls);
        }
    }

    public function test_a_stream_and_the_api_pass_through_use_the_transport(): void
    {
        $client = $this->client(body: ['data' => ['ok' => true]]);

        $client->stream('GET', 'projects/site1/files/download', ['query' => ['path' => 'a.txt']]);
        $client->proxyApi('GET', 'projects/site1', 'caller-token');

        $this->assertSame(['projects/site1/files/download', 'projects/site1'], array_column($this->calls, 1));
        $this->assertTrue($this->calls[0][2]['stream']);
        Http::assertNothingSent();
    }

    public function test_a_connection_without_a_transport_still_uses_http(): void
    {
        // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> DomainCollection
        Http::fake(['https://engine.example.com/api/projects/site1/domains' => Http::response(['data' => []])]);

        $client = new EngineClient(new EngineConnection(EngineConnection::DEFAULT_ID, 'https://engine.example.com/api', '1|token'));
        (new DomainsApi($client))->domains(new EngineProject(EngineConnection::DEFAULT_ID, 'site1'));

        Http::assertSentCount(1);
    }
}
