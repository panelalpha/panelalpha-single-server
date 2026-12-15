<?php

namespace PanelAlpha\ClientArea\Support;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;

/**
 * Buffers a raw request body to a seekable temp stream.
 *
 * The Client Area posts an archive as the raw request body
 * (`Content-Type: application/octet-stream`; `FilesUploadVersionModal.vue:497-509`).
 * `php://input` is a non-seekable stream, so an Engine multipart upload of it is
 * sent chunked and holds no Content-Length; the file-manager multipart path
 * works because PHP stores the part on disk first. Copying the body to
 * `php://temp` in fixed chunks keeps it off the PHP heap (the stream spills to
 * disk after 2 MB) and gives the Engine call a sized, seekable stream. A body at
 * the advertised 256 MB limit (plus multipart overhead) then fits the web pool.
 */
final class RequestBody
{
    /** Bytes copied per read; keeps the copy off the PHP heap. */
    public const int CHUNK_BYTES = 1_048_576;

    /**
     * Hands the buffered body to $use and closes it afterwards. Guzzle's
     * stream wrapper owns a resource it was given and closes it when the
     * response is freed, so it is closed only while still open.
     *
     * @template T
     *
     * @param  callable(resource): T  $use
     * @return T
     */
    public static function using(Request $request, callable $use): mixed
    {
        $contents = self::buffer($request);

        try {
            return $use($contents);
        } finally {
            if (is_resource($contents)) {
                fclose($contents);
            }
        }
    }

    /**
     * @return resource a rewound, seekable temp stream with the whole body
     */
    public static function buffer(Request $request)
    {
        /** @var mixed $source */
        $source = self::uploadedFile($request) ?? self::readContent($request);
        $buffer = fopen('php://temp', 'wb+');
        if ($buffer === false) {
            abort(500, 'Unable to buffer the uploaded archive.');
        }

        if (is_resource($source)) {
            while (! feof($source)) {
                $chunk = fread($source, self::CHUNK_BYTES);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                fwrite($buffer, $chunk);
            }
        }

        rewind($buffer);

        return $buffer;
    }

    /**
     * PHP parses a multipart/form-data body into $_FILES and leaves
     * `php://input` empty, so a script that posts the archive as a form field
     * would otherwise send nothing. Its one uploaded file is the archive.
     *
     * @return resource|null
     */
    private static function uploadedFile(Request $request)
    {
        $files = array_values(array_filter(
            $request->allFiles(),
            static fn (mixed $file): bool => $file instanceof UploadedFile && $file->isValid(),
        ));
        if (count($files) !== 1) {
            return null;
        }

        /** @var UploadedFile $file */
        $file = $files[0];
        $handle = fopen($file->getRealPath() ?: $file->getPathname(), 'rb');

        return $handle === false ? null : $handle;
    }

    /**
     * The Symfony base type is used on purpose: the Laravel plugin's Psalm stub
     * declares `Illuminate\Http\Request::getContent()` without the `$asResource`
     * parameter (psalm/plugin-laravel stubs/common/Http/Request.phpstub:227).
     *
     * @return resource
     */
    private static function readContent(SymfonyRequest $request)
    {
        return $request->getContent(true);
    }
}
