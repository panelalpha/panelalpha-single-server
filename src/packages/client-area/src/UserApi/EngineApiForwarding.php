<?php

namespace PanelAlpha\ClientArea\UserApi;

use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\Client\Response as EngineResponse;
use Illuminate\Http\Request;
use PanelAlpha\ClientArea\Support\Payload;
use Symfony\Component\HttpFoundation\Response;

/**
 * Passing a REST call through the panel to an Engine: the request headers a
 * client sends that the Engine needs, the body size the panel accepts, and
 * the Engine's answer streamed back (status, the headers a client needs, the
 * body chunk by chunk, never buffered). Shared by Community's owner proxy
 * (`<panel>/api/engine`) and the Admin Area's server API.
 */
final class EngineApiForwarding
{
    /** Request headers a REST client sends and the Engine needs upstream. */
    public const array FORWARD_REQUEST_HEADERS = [
        'Accept',
        'Content-Type',
        'If-None-Match',
        'If-Modified-Since',
        'Range',
    ];

    /** Response headers a REST client needs back. */
    public const array FORWARD_RESPONSE_HEADERS = [
        'Content-Type',
        'Content-Disposition',
        'Content-Range',
        'Accept-Ranges',
        'Cache-Control',
        'ETag',
        'Last-Modified',
        'Location',
        'Retry-After',
    ];

    /** Multipart overhead over the upload limit, as nginx allows. */
    private const int BODY_HEADROOM_BYTES = 1048576;

    /**
     * @return array<string, string>
     */
    public static function requestHeaders(Request $request): array
    {
        $headers = ['Accept' => 'application/json'];
        foreach (self::FORWARD_REQUEST_HEADERS as $name) {
            $value = $request->header($name);
            if (is_string($value) && $value !== '') {
                $headers[$name] = $value;
            }
        }

        return $headers;
    }

    public static function tooLarge(Request $request): bool
    {
        $length = Payload::int($request->header('Content-Length'));

        return $length !== null && $length > (Payload::int(config('client-area.upload_max_bytes')) ?? 268435456) + self::BODY_HEADROOM_BYTES;
    }

    /**
     * @return array<string, string>
     */
    public static function responseHeaders(EngineResponse $response): array
    {
        $headers = [];
        foreach (self::FORWARD_RESPONSE_HEADERS as $name) {
            $value = $response->header($name);
            if ($value !== '') {
                $headers[$name] = $value;
            }
        }

        return $headers;
    }

    public static function stream(EngineResponse $response): Response
    {
        $body = $response->toPsrResponse()->getBody();

        return response()->stream(static function () use ($body): void {
            try {
                while (! $body->eof()) {
                    $chunk = $body->read(8192);
                    if ($chunk === '') {
                        continue;
                    }

                    echo $chunk;
                    if (ob_get_level() > 0) {
                        ob_flush();
                    }
                    flush();
                }
            } catch (GuzzleException|\RuntimeException $e) {
                report($e);
            }
        }, $response->status(), self::responseHeaders($response));
    }
}
