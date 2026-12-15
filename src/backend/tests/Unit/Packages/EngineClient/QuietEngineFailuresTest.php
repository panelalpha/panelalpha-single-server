<?php

namespace Tests\Unit\Packages\EngineClient;

use PanelAlpha\EngineClient\Events\QuietEngineFailures;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class QuietEngineFailuresTest extends TestCase
{
    public function test_the_scope_is_active_inside_run_only_and_nests(): void
    {
        $this->assertFalse(QuietEngineFailures::active());

        $seen = QuietEngineFailures::run(function (): array {
            $outer = QuietEngineFailures::active();
            $inner = QuietEngineFailures::run(static fn (): bool => QuietEngineFailures::active());

            return [$outer, $inner, QuietEngineFailures::active()];
        });

        $this->assertSame([true, true, true], $seen);
        $this->assertFalse(QuietEngineFailures::active());
    }

    public function test_a_throwing_call_leaves_the_scope(): void
    {
        try {
            QuietEngineFailures::run(static function (): never {
                throw new RuntimeException('Engine busy');
            });
        } catch (RuntimeException) {
        }

        $this->assertFalse(QuietEngineFailures::active());
    }
}
