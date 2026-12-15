<?php

namespace PanelAlpha\ClientArea\Projects;

/**
 * A Lighthouse performance score as the loading-speed card reads it: a
 * fraction from 0 to 1 (the card shows it times 100), else null.
 */
final class PerformanceScore
{
    public static function of(mixed $value): ?float
    {
        return (is_int($value) || is_float($value)) && $value >= 0 && $value <= 1 ? (float) $value : null;
    }
}
