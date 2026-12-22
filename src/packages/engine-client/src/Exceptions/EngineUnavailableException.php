<?php

namespace PanelAlpha\EngineClient\Exceptions;

use PanelAlpha\EngineClient\EngineConnection;
use PanelAlpha\EngineClient\Support\TransportFailure;
use Throwable;

/**
 * The Engine could not be reached (DNS, TCP, TLS, timeout).
 */
class EngineUnavailableException extends EngineException
{
    /**
     * @param  bool  $transport  the Engine did not answer at all, so the message
     *                           names its address and the transport error
     * @param  bool  $waitedOutTimeout  a streamed call failed only once its whole timeout had passed
     */
    public function __construct(
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
        public readonly bool $transport = false,
        public readonly bool $waitedOutTimeout = false,
    ) {
        parent::__construct($message, $code, $previous);
    }

    public static function from(EngineConnection $connection, Throwable $previous, bool $waitedOutTimeout = false): self
    {
        return new self("Engine #{$connection->id} is unreachable: {$previous->getMessage()}", previous: $previous, transport: true, waitedOutTimeout: $waitedOutTimeout);
    }

    /**
     * The Engine took the call and did not answer it in time (cURL 28 after
     * connecting, or a streamed call that waited out its timeout): the work
     * the call started may still be going on there, so the caller cannot tell
     * it failed.
     */
    public function answeredTooSlowly(): bool
    {
        return $this->waitedOutTimeout || TransportFailure::timedOutAfterConnecting($this->getPrevious()?->getPrevious());
    }

    /** The Engine took the call and its answer never came, so what the call asked for may be half done. */
    public function cutOff(): bool
    {
        return TransportFailure::cutOff($this->getPrevious()?->getPrevious());
    }

    /**
     * An Engine answer that means "busy, retry" rather than "bad request": the
     * task-log stream's 503 with `Retry-After`. Exposed so a caller
     * can treat it as the Engine being down.
     */
    public static function fromStatus(int $status, ?Throwable $previous = null): self
    {
        return new self("The Engine answered HTTP {$status}.", previous: $previous);
    }
}
