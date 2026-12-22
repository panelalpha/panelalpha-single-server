<?php

namespace PanelAlpha\EngineClient\Support;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use Throwable;

/**
 * What a failed transfer says of the Engine, read from the cURL handler
 * context of Guzzle's exception, never from the message text. Any
 * other throwable says nothing (errno 0).
 */
final class TransportFailure
{
    private const int COULD_NOT_RESOLVE_HOST = 6;

    private const int COULD_NOT_CONNECT = 7;

    private const int TIMED_OUT = 28;

    private const int GOT_NOTHING = 52;

    private const int RECEIVE_FAILED = 56;

    public static function timedOut(?Throwable $transport): bool
    {
        return self::errno($transport) === self::TIMED_OUT;
    }

    /**
     * The Engine could not be reached: DNS or TCP never connected, or a
     * timeout before anything was connected.
     */
    public static function neverConnected(?Throwable $transport): bool
    {
        $errno = self::errno($transport);
        if ($errno === self::COULD_NOT_RESOLVE_HOST || $errno === self::COULD_NOT_CONNECT) {
            return true;
        }

        return $errno === self::TIMED_OUT && ! self::connected($transport);
    }

    /**
     * A timeout after the connection was made: the Engine took the call and
     * did not answer in time, so it is not proof the Engine is down.
     */
    public static function timedOutAfterConnecting(?Throwable $transport): bool
    {
        return self::errno($transport) === self::TIMED_OUT && self::connected($transport);
    }

    /**
     * The Engine took the call and went away before its answer (a restart, a
     * crash, a timeout): the work may be done, half done or still going on.
     */
    public static function cutOff(?Throwable $transport): bool
    {
        return in_array(self::errno($transport), [self::GOT_NOTHING, self::RECEIVE_FAILED], true) || self::timedOutAfterConnecting($transport);
    }

    private static function errno(?Throwable $transport): int
    {
        return Payload::int(self::context($transport)['errno'] ?? null) ?? 0;
    }

    /** A connect time or a peer address means a connection was made. */
    private static function connected(?Throwable $transport): bool
    {
        $context = self::context($transport);

        return (float) Payload::string($context['connect_time'] ?? null) > 0.0
            || (is_string($context['primary_ip'] ?? null) && $context['primary_ip'] !== '');
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function context(?Throwable $transport): array
    {
        return $transport instanceof ConnectException || $transport instanceof RequestException ? $transport->getHandlerContext() : [];
    }
}
