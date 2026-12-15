<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

use GuzzleHttp\Psr7\Utils;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\EngineClient;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;

/**
 * One window of a file an Engine operation answers with, for a tool that
 * reads it piece by piece ({@see EngineTool::RETURNS_FILE}).
 */
final class EngineFileWindow
{
    /** The largest window, in bytes (base64 makes it about 64 KB). */
    public const int MAX_BYTES = 49152;

    /**
     * @param  array<string, mixed>  $options  the request's own
     * @param  array<string, mixed>  $arguments  the tool's: `offset` and `length`
     * @return array{filename: string|null, mime_type: string, size: int|null, offset: int, length: int, next_offset: int|null, more: bool, encoding: string, content: string}
     */
    public static function read(EngineClient $engine, string $method, string $path, array $options, array $arguments): array
    {
        $offset = max(0, Payload::int($arguments['offset'] ?? null) ?? 0);
        $length = max(1, min(Payload::int($arguments['length'] ?? null) ?? self::MAX_BYTES, self::MAX_BYTES));

        // One byte past the window says whether there is more.
        try {
            $response = $engine->stream($method, $path, [...$options, 'headers' => ['Range' => 'bytes='.$offset.'-'.($offset + $length)]]);
        } catch (EngineRequestException $e) {
            return self::pastTheEnd($e, $offset) ?? throw $e;
        }
        $body = $response->toPsrResponse()->getBody();
        try {
            $partial = $response->status() === 206;
            if (! $partial) {
                // An Engine that sends the whole file: skip to the window.
                $skipped = 0;
                while ($skipped < $offset && ! $body->eof()) {
                    $skipped += strlen($body->read(min(65536, $offset - $skipped)));
                }
            }
            $bytes = Utils::copyToString($body, $length + 1);
        } finally {
            $body->close();
        }

        $more = strlen($bytes) > $length;
        $bytes = substr($bytes, 0, $length);
        $text = self::wholeUtf8($bytes, $more);
        if ($text !== null) {
            $bytes = $text;
        }

        return [
            'filename' => self::filename($response->header('Content-Disposition')),
            'mime_type' => explode(';', $response->header('Content-Type'))[0] ?: 'application/octet-stream',
            'size' => self::size($response->header($partial ? 'Content-Range' : 'Content-Length')),
            'offset' => $offset,
            'length' => strlen($bytes),
            'next_offset' => $more ? $offset + strlen($bytes) : null,
            'more' => $more,
            'encoding' => $text !== null ? 'utf-8' : 'base64',
            'content' => $text ?? base64_encode($bytes),
        ];
    }

    /**
     * The empty window when the Engine answered 416 because nothing is at
     * `offset`: an empty file has no byte 0, so no range of it can be
     * satisfied; the 416's `Content-Range` names the size. Null for any
     * other failure.
     *
     * @return array{filename: string|null, mime_type: string, size: int, offset: int, length: int, next_offset: null, more: false, encoding: string, content: string}|null
     */
    private static function pastTheEnd(EngineRequestException $e, int $offset): ?array
    {
        $response = $e->response;
        if ($e->engineStatus !== 416 || $response === null) {
            return null;
        }
        $size = self::size($response->header('Content-Range'));
        if ($size === null || $offset < $size) {
            return null;
        }

        return [
            'filename' => self::filename($response->header('Content-Disposition')),
            'mime_type' => explode(';', $response->header('Content-Type'))[0] ?: 'application/octet-stream',
            'size' => $size,
            'offset' => $offset,
            'length' => 0,
            'next_offset' => null,
            'more' => false,
            'encoding' => 'utf-8',
            'content' => '',
        ];
    }

    /**
     * The window as text, or null when it is not text. A window that stops
     * inside a multibyte character leaves those bytes to the next one.
     */
    private static function wholeUtf8(string $bytes, bool $more): ?string
    {
        if (str_contains($bytes, "\0")) {
            return null;
        }
        for ($cut = 0; $cut <= ($more ? 3 : 0) && $cut < strlen($bytes); $cut++) {
            $candidate = $cut === 0 ? $bytes : substr($bytes, 0, -$cut);
            if (mb_check_encoding($candidate, 'UTF-8')) {
                return $candidate;
            }
        }

        return $bytes === '' ? '' : null;
    }

    /** The file's size a `Content-Length` (`123`) or `Content-Range` (`bytes 0-9/123`) gives; null when unknown. */
    private static function size(string $header): ?int
    {
        return preg_match('#(?:^|/)(\d+)$#', trim($header), $match) === 1 ? (int) $match[1] : null;
    }

    /** The file name a `Content-Disposition` header gives; null without one. */
    private static function filename(string $disposition): ?string
    {
        if (preg_match("/filename\\*=UTF-8''([^;]+)/i", $disposition, $match) === 1) {
            return rawurldecode(trim($match[1]));
        }
        // A quoted name keeps its `\"` escapes and its spaces.
        if (preg_match('/filename="((?:[^"\\\\]|\\\\.)*)"/i', $disposition, $match) === 1) {
            return (string) preg_replace('/\\\\(.)/s', '$1', $match[1]);
        }
        if (preg_match('/filename=([^";\s]+)/i', $disposition, $match) === 1) {
            return $match[1];
        }

        return null;
    }
}
