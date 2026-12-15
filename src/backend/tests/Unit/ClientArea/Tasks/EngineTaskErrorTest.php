<?php

namespace Tests\Unit\ClientArea\Tasks;

use PanelAlpha\ClientArea\Tasks\EngineTaskError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EngineTaskErrorTest extends TestCase
{
    /**
     * @return array<string, array{array<string, mixed>, ?string}>
     */
    public static function detailsProvider(): array
    {
        return [
            'the error' => [['error' => 'Boom.', 'problems' => [['message' => 'Other.']]], 'Boom.'],
            'the first problem with a message' => [['error' => '', 'problems' => [['code' => 'x'], ['message' => ''], ['message' => 'Second.'], ['message' => 'Third.']]], 'Second.'],
            'an error that is no text' => [['error' => ['Boom.']], null],
            'nothing' => [[], null],
        ];
    }

    /**
     * @param  array<string, mixed>  $details
     */
    #[DataProvider('detailsProvider')]
    public function test_the_reason_a_task_failed(array $details, ?string $expected): void
    {
        $this->assertSame($expected, EngineTaskError::ofDetails($details));
        $this->assertSame($expected, EngineTaskError::message(['status' => 'failed', 'details' => $details]));
    }

    public function test_a_task_without_details_has_no_reason(): void
    {
        $this->assertNull(EngineTaskError::message(['status' => 'failed']));
        $this->assertNull(EngineTaskError::message(['status' => 'failed', 'details' => 'x']));
    }
}
