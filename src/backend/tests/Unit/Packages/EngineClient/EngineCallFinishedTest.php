<?php

namespace Tests\Unit\Packages\EngineClient;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as PsrRequest;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use PanelAlpha\EngineClient\EngineClient;
use PanelAlpha\EngineClient\EngineConnection;
use PanelAlpha\EngineClient\Events\EngineCallFinished;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineUnavailableException;
use RuntimeException;
use Tests\TestCase;

/**
 * The call log event (`EngineCallFinished`): `send()`/`stream()` report every
 * call but a successful GET – a write, a non-2xx answer, a connection failure,
 * a timeout – masked, with its timing; a streamed answer is never read for it,
 * and a listener that fails never breaks the call. No database.
 */
final class EngineCallFinishedTest extends TestCase
{
    private const URL = 'https://engine.example.com:2011/api';

    /** @var list<EngineCallFinished> */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->calls = [];
        Event::listen(EngineCallFinished::class, function (EngineCallFinished $call): void {
            $this->calls[] = $call;
        });
    }

    private function client(int $id = EngineConnection::DEFAULT_ID): EngineClient
    {
        return new EngineClient(new EngineConnection($id, self::URL, '7|sEcReT-panel-token'));
    }

    private function connectException(int $errno, float $connectTime = 0.0): ConnectionException
    {
        return new ConnectionException(
            "cURL error {$errno}: failed",
            0,
            new ConnectException("cURL error {$errno}: failed", new PsrRequest('POST', self::URL.'/projects'), null, ['errno' => $errno, 'connect_time' => $connectTime, 'primary_ip' => '']),
        );
    }

    public function test_a_successful_get_is_not_reported(): void
    {
        // Engine: core/app/Http/Controllers/UserController.php:87
        Http::fake(['engine.example.com:2011/*' => Http::response(['data' => []])]);

        $this->client()->get('projects/all', ['with_domain_names' => 1]);

        $this->assertSame([], $this->calls);
    }

    public function test_a_write_is_reported_with_both_sides_masked_and_timed(): void
    {
        // Engine: core/app/Http/Controllers/User/Mysql/UserController.php:129 -> UserController::store (MysqlUserResource)
        Http::fake(['engine.example.com:2011/*' => Http::response(['data' => ['id' => 3, 'username' => 'site1_app', 'password' => 'echoed-secret']], 201, ['Set-Cookie' => 'engine_session=abc', 'X-Request-Id' => 'r-1'])]);

        $this->client()->post('projects/site1/mysql/users', ['username' => 'site1_app', 'password' => 'Pa55-w0rd!', 'host' => '%']);

        $this->assertCount(1, $this->calls);
        $call = $this->calls[0];
        $this->assertSame(EngineConnection::DEFAULT_ID, $call->engineId);
        $this->assertSame(self::URL, $call->baseUrl);
        $this->assertSame('POST', $call->method);
        $this->assertSame('projects/site1/mysql/users', $call->path);
        $this->assertSame('site1', $call->projectUsername());
        $this->assertSame(201, $call->status);
        $this->assertNull($call->error);
        $this->assertGreaterThanOrEqual(0, $call->durationMs);
        $this->assertSame(['[redacted]'], $call->requestHeaders['Authorization']);
        $this->assertSame('{"username":"site1_app","password":"[redacted]","host":"%"}', $call->requestBody);
        $this->assertSame(['[redacted]'], $call->responseHeaders['Set-Cookie']);
        $this->assertSame(['r-1'], $call->responseHeaders['X-Request-Id']);
        $this->assertSame('{"data":{"id":3,"username":"site1_app","password":"[redacted]"}}', $call->responseBody);
        $this->assertFalse($call->failed());
        $this->assertStringNotContainsString('sEcReT-panel-token', serialize($call));
    }

    public function test_a_failed_get_is_reported_with_the_answer(): void
    {
        // Engine: core/app/Exceptions/Handler.php:80
        Http::fake(['engine.example.com:2011/*' => Http::response(['message' => 'Project not found'], 404)]);

        try {
            $this->client()->get('projects/nobody', ['token' => 'abc', 'page' => 2]);
            $this->fail('A 404 must throw.');
        } catch (EngineRequestException) {
        }

        $this->assertCount(1, $this->calls);
        $this->assertSame('GET', $this->calls[0]->method);
        $this->assertSame('projects/nobody?token=%5Bredacted%5D&page=2', $this->calls[0]->path);
        $this->assertSame(404, $this->calls[0]->status);
        $this->assertSame('', $this->calls[0]->requestBody);
        $this->assertSame('{"message":"Project not found"}', $this->calls[0]->responseBody);
        $this->assertTrue($this->calls[0]->failed());
    }

    public function test_a_connection_failure_is_reported_without_an_answer(): void
    {
        // Defensive (not an Engine shape): Guzzle ConnectException handler context (guzzlehttp/guzzle CurlFactory::createRejection), cURL error 7 refused
        Http::fake(fn () => throw $this->connectException(7));

        try {
            $this->client()->post('projects', ['domain' => 'site1.example.com']);
            $this->fail('A transport failure must throw.');
        } catch (EngineUnavailableException) {
        }

        $this->assertCount(1, $this->calls);
        $this->assertNull($this->calls[0]->status);
        $this->assertSame('cURL error 7: failed', $this->calls[0]->error);
        $this->assertSame('{"domain":"site1.example.com"}', $this->calls[0]->requestBody);
        $this->assertSame(['[redacted]'], $this->calls[0]->requestHeaders['Authorization']);
        $this->assertSame([], $this->calls[0]->responseHeaders);
        $this->assertSame('', $this->calls[0]->responseBody);
        $this->assertTrue($this->calls[0]->failed());
    }

    public function test_a_timed_out_read_is_reported_too(): void
    {
        // Defensive (not an Engine shape): Guzzle ConnectException handler context, cURL error 28 after the connection was made
        Http::fake(fn () => throw $this->connectException(28, 0.2));

        try {
            $this->client()->get('projects/site1');
        } catch (EngineUnavailableException) {
        }

        $this->assertCount(1, $this->calls);
        $this->assertSame('GET', $this->calls[0]->method);
        $this->assertNull($this->calls[0]->status);
        $this->assertSame('cURL error 28: failed', $this->calls[0]->error);
    }

    public function test_a_lighthouse_report_is_a_post_and_is_reported(): void
    {
        // Engine: core/app/Http/Controllers/LighthouseController.php:54 -> LighthouseController::generateReport
        Http::fake(['engine.example.com:2011/*' => Http::response(['data' => ['categories' => ['performance' => ['score' => 0.91]]]])]);

        $this->client()->post('lighthouse/generate-report', ['url' => 'https://site1.example.com', 'desktop_preset' => true, 'summary' => true]);

        $this->assertCount(1, $this->calls);
        $this->assertSame('lighthouse/generate-report', $this->calls[0]->path);
        $this->assertNull($this->calls[0]->projectUsername());
    }

    public function test_an_upload_keeps_only_the_size_of_its_body(): void
    {
        // Engine: core/app/Http/Controllers/User/FileController.php:712 -> FileController::upload
        Http::fake(['engine.example.com:2011/*' => Http::response(['data' => ['path' => 'public_html/a.txt']])]);

        $this->client()->upload('projects/site1/files/upload', ['path' => 'public_html'], ['name' => 'file', 'contents' => 'hello world', 'filename' => 'a.txt']);

        $this->assertCount(1, $this->calls);
        $this->assertMatchesRegularExpression('/^\[multipart body, \d+ bytes\]$/', $this->calls[0]->requestBody);
        $this->assertStringNotContainsString('hello world', $this->calls[0]->requestBody);
    }

    public function test_a_streamed_read_is_neither_reported_nor_read_for_the_log(): void
    {
        // Engine: core/app/Http/Controllers/TaskController.php:352 -> TaskController::ndjsonStream
        Http::fake(['engine.example.com:2011/*' => Http::response("{\"type\":\"line\",\"id\":1,\"message\":\"a\"}\n{\"type\":\"finish\",\"status\":\"finished\"}\n", 200, ['Content-Type' => 'application/x-ndjson'])]);

        $frames = [];
        $finish = $this->client()->streamTaskLogs(5, static function (string $type) use (&$frames): void {
            $frames[] = $type;
        });

        $this->assertSame(['line', 'finish'], $frames);
        $this->assertSame('finished', $finish['status']);
        $this->assertSame([], $this->calls);
    }

    public function test_a_failed_stream_is_reported_without_reading_its_body(): void
    {
        // Engine: core/app/Http/Controllers/TaskController.php:343 -> TaskController::streamLogs (503 with Retry-After while the limiter is full)
        Http::fake(['engine.example.com:2011/*' => Http::response(['message' => 'Too many log streams.', 'error_type' => 'log_stream_limit'], 503, ['Retry-After' => '5'])]);

        try {
            $this->client()->streamTaskLogs(5, static function (): void {});
            $this->fail('A 503 must throw.');
        } catch (EngineUnavailableException) {
        }

        $this->assertCount(1, $this->calls);
        $this->assertSame(503, $this->calls[0]->status);
        $this->assertSame(['5'], $this->calls[0]->responseHeaders['Retry-After']);
        $this->assertSame(EngineCallFinished::STREAMED_BODY, $this->calls[0]->responseBody);
    }

    public function test_a_failing_listener_never_breaks_the_call_and_is_reported_once(): void
    {
        Exceptions::fake();
        // A clean process: the client reports a failing listener once per process.
        (new \ReflectionProperty(EngineClient::class, 'recordFailureReported'))->setValue(null, false);
        Event::listen(EngineCallFinished::class, static function (): void {
            throw new RuntimeException('the log table is gone');
        });
        // Engine: core/app/Http/Controllers/User/DomainController.php:323 -> DomainController::store (DomainResource)
        Http::fake(['engine.example.com:2011/*' => Http::response(['data' => ['id' => 9, 'domain' => 'shop.example.com']], 201)]);

        $first = $this->client()->post('projects/site1/domains', ['domain' => 'shop.example.com']);
        $second = $this->client()->post('projects/site1/domains', ['domain' => 'shop.example.com']);

        $this->assertSame(9, $first->json('data.id'));
        $this->assertSame(201, $second->status());
        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(static fn (RuntimeException $e): bool => $e->getMessage() === 'the log table is gone');
    }

    public function test_each_engine_reports_its_own_connection(): void
    {
        // Engine: core/app/Http/Controllers/User/DomainController.php:323 -> DomainController::store (DomainResource)
        Http::fake(['engine.example.com:2011/*' => Http::response(['data' => ['id' => 9, 'domain' => 'shop.example.com']], 201)]);

        $this->client(1)->post('projects/site1/domains', ['domain' => 'shop.example.com']);
        $this->client(2)->post('projects/site2/domains', ['domain' => 'shop.example.com']);

        $this->assertSame([1, 2], array_map(static fn (EngineCallFinished $call): int => $call->engineId, $this->calls));
    }

    public function test_the_api_pass_through_with_a_callers_token_is_not_the_panels_call(): void
    {
        // Engine: core/app/Http/Controllers/User/DomainController.php:323 -> DomainController::store (DomainResource)
        Http::fake(['engine.example.com:2011/*' => Http::response(['data' => ['id' => 9]], 201)]);

        $this->client()->proxyApi('POST', 'projects/site1/domains', 'caller-token', ['json' => ['domain' => 'shop.example.com']]);

        $this->assertSame([], $this->calls);
    }
}
