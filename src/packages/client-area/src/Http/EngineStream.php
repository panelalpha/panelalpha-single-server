<?php

namespace PanelAlpha\ClientArea\Http;

use Illuminate\Http\Client\Response;
use Psr\Http\Message\StreamInterface;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * An Engine answer passed through to the browser without buffering: its
 * status, the headers named, and the body echoed in chunks as it arrives.
 */
final class EngineStream
{
    /** The headers a download or a media stream needs to seek and to be sized. */
    public const array DOWNLOAD_HEADERS = ['Content-Type', 'Content-Length', 'Content-Range', 'Accept-Ranges'];

    private const int CHUNK_BYTES = 8192;

    /**
     * The named headers the Engine answered, leaving out the empty ones.
     *
     * @param  list<string>  $names
     * @return array<string, string>
     */
    public static function headers(Response $response, array $names = self::DOWNLOAD_HEADERS): array
    {
        $headers = [];
        foreach ($names as $name) {
            $value = $response->header($name);
            if ($value !== '') {
                $headers[$name] = $value;
            }
        }

        return $headers;
    }

    /**
     * @param  array<string, string>  $headers
     */
    public static function response(Response $response, array $headers): StreamedResponse
    {
        $body = $response->toPsrResponse()->getBody();

        return response()->stream(static function () use ($body): void {
            self::pump($body);
        }, $response->status(), $headers);
    }

    public static function pump(?StreamInterface $body): void
    {
        if ($body === null) {
            return;
        }

        while (! $body->eof()) {
            echo $body->read(self::CHUNK_BYTES);
        }
    }
}
