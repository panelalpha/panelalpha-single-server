<?php

namespace PanelAlpha\EngineClient\Support;

use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;
use Throwable;

/**
 * The stable codes an Engine refusal carries: the answer's `code`, then each
 * of its `problems[].code`, in that order and without empty ones. A failure
 * that is no Engine refusal carries none.
 */
final class RefusalCodes
{
    /**
     * @return list<string>
     */
    public static function of(Throwable $e): array
    {
        if ($e instanceof EngineValidationException) {
            return $e->problemCodes();
        }
        if (! $e instanceof EngineRequestException) {
            return [];
        }
        $code = $e->engineCode ?? '';

        return $code === '' ? $e->problemCodes() : [$code, ...$e->problemCodes()];
    }
}
