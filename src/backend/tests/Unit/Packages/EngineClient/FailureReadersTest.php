<?php

namespace Tests\Unit\Packages\EngineClient;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;
use PanelAlpha\EngineClient\Support\OptionalRoute;
use PanelAlpha\EngineClient\Support\RefusalCodes;
use PanelAlpha\EngineClient\Support\TransportFailure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\TestNetwork;

/**
 * The readers of a failed Engine call: what a transport failure says of the
 * Engine, which codes a refusal carries, and a route an older Engine lacks.
 */
final class FailureReadersTest extends TestCase
{
    /**
     * @return array<string, array{int, float, string, bool, bool, bool}>
     */
    public static function transportFailures(): array
    {
        // [errno, connect_time, primary_ip, timedOut, neverConnected, timedOutAfterConnecting]
        return [
            'could not resolve' => [6, 0.0, '', false, true, false],
            'refused' => [7, 0.0, '', false, true, false],
            'connect timeout' => [28, 0.0, '', true, true, false],
            'read timeout after connect_time' => [28, 0.4, '', true, false, true],
            'read timeout with a peer address' => [28, 0.0, TestNetwork::private(), true, false, true],
            'TLS failure' => [35, 0.2, TestNetwork::private(), false, false, false],
        ];
    }

    #[DataProvider('transportFailures')]
    public function test_a_transport_failure_is_read_from_its_handler_context(int $errno, float $connectTime, string $primaryIp, bool $timedOut, bool $neverConnected, bool $afterConnecting): void
    {
        $failure = new ConnectException("cURL error {$errno}", new Request('GET', 'https://engine.example.com/api'), null, [
            'errno' => $errno,
            'connect_time' => $connectTime,
            'primary_ip' => $primaryIp,
        ]);

        $this->assertSame($timedOut, TransportFailure::timedOut($failure));
        $this->assertSame($neverConnected, TransportFailure::neverConnected($failure));
        $this->assertSame($afterConnecting, TransportFailure::timedOutAfterConnecting($failure));
    }

    public function test_any_other_throwable_says_nothing_of_the_engine(): void
    {
        foreach ([null, new RuntimeException('cURL error 7')] as $failure) {
            $this->assertFalse(TransportFailure::timedOut($failure));
            $this->assertFalse(TransportFailure::neverConnected($failure));
            $this->assertFalse(TransportFailure::timedOutAfterConnecting($failure));
        }
    }

    public function test_a_refusal_carries_its_code_then_its_problems_codes_without_empty_ones(): void
    {
        $refusal = new EngineRequestException(409, 'Busy.', null, 'project_busy', [
            ['code' => 'deploy_busy'],
            ['code' => ''],
            ['field' => 'name'],
            ['code' => 'database_exists'],
        ]);

        $this->assertSame(['project_busy', 'deploy_busy', 'database_exists'], RefusalCodes::of($refusal));
        $this->assertSame(['database_exists'], RefusalCodes::of(new EngineRequestException(409, 'Taken.', null, '', [['code' => 'database_exists']])));
        $this->assertSame(['source_kind_mismatch'], RefusalCodes::of(new EngineValidationException('Refused.', [], [['code' => 'source_kind_mismatch']])));
        $this->assertSame([], RefusalCodes::of(new RuntimeException('project_busy')));
    }

    public function test_a_refusal_names_its_problems_by_code(): void
    {
        $problems = [['code' => 'name_taken'], ['code' => null], ['code' => ['nested']], ['field' => 'name']];

        foreach ([new EngineValidationException('Refused.', [], $problems), new EngineRequestException(409, 'Refused.', null, 'project_busy', $problems)] as $refusal) {
            $this->assertSame(['name_taken'], $refusal->problemCodes());
            $this->assertTrue($refusal->hasProblem('name_unavailable', 'name_taken'));
            $this->assertFalse($refusal->hasProblem('project_busy'));
            $this->assertFalse($refusal->hasProblem());
        }
    }

    public function test_a_missing_route_answers_null_and_any_other_failure_is_the_callers(): void
    {
        $this->assertSame('answer', OptionalRoute::call(static fn (): string => 'answer'));
        $this->assertNull(OptionalRoute::call(static fn () => throw new EngineRequestException(404, 'Not Found')));
        $this->assertNull(OptionalRoute::call(static fn () => throw new EngineRequestException(405, 'Method Not Allowed')));

        $this->expectException(EngineRequestException::class);
        $this->expectExceptionMessage('Forbidden');
        OptionalRoute::call(static fn () => throw new EngineRequestException(403, 'Forbidden'));
    }
}
