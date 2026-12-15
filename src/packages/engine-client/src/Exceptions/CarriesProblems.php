<?php

namespace PanelAlpha\EngineClient\Exceptions;

use PanelAlpha\EngineClient\Support\Payload;

/**
 * The codes of the `problems[]` an Engine refusal carries: stable, unlike its
 * messages, so they are what a caller decides by.
 */
trait CarriesProblems
{
    /**
     * In the Engine's order, without empty ones.
     *
     * @return list<string>
     */
    public function problemCodes(): array
    {
        $codes = array_map(
            static fn (array $problem): ?string => Payload::nullableString($problem['code'] ?? null),
            $this->problems,
        );

        return array_values(array_filter($codes, static fn (?string $code): bool => $code !== null && $code !== ''));
    }

    /** Whether the refusal carries any of these codes. */
    public function hasProblem(string ...$codes): bool
    {
        return array_intersect($this->problemCodes(), $codes) !== [];
    }
}
