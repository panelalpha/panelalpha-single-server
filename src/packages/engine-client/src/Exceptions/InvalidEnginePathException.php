<?php

namespace PanelAlpha\EngineClient\Exceptions;

use PanelAlpha\EngineClient\EnginePath;

/**
 * A value in an Engine request path that would change which operation or
 * project the path names ({@see EnginePath}). Refused before the request is
 * sent, as the Engine refuses bad input: a 422 with the reason.
 */
final class InvalidEnginePathException extends EngineValidationException
{
    public static function segment(string $segment): self
    {
        $message = 'A name may not be empty, `.` or `..`, or contain `\\` or a control character.';

        return new self($message, ['path' => [$message]]);
    }
}
