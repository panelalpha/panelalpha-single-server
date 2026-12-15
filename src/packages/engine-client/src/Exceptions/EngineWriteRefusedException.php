<?php

namespace PanelAlpha\EngineClient\Exceptions;

use RuntimeException;

/**
 * A request that would change an Engine, refused before it was sent because
 * the Engines may only be read now ({@see \PanelAlpha\EngineClient\EngineWriteGuard}).
 *
 * Facts only: the method and the path (or MCP URL) refused. It is not an
 * EngineException, so a `catch (EngineException)` does not take it for an
 * Engine that failed and carry on as if the change were made; the caller
 * decides what its user sees.
 */
final class EngineWriteRefusedException extends RuntimeException
{
    public function __construct(
        public readonly string $method,
        public readonly string $path,
    ) {
        parent::__construct("The Engines are read-only: {$method} {$path} was not sent.");
    }

    public static function for(string $method, string $path): self
    {
        return new self(strtoupper($method), ltrim($path, '/'));
    }
}
