<?php

namespace PanelAlpha\ClientArea\Projects;

/**
 * One image of a {@see PageScreenshot}: a Lighthouse `data:` URI, split into
 * its type and base64 data, with its size when PHP can read it.
 */
final readonly class PageImage
{
    public function __construct(
        public string $mimeType,
        public string $base64,
        public ?int $width = null,
        public ?int $height = null,
    ) {}

    /** The image of a `data:image/…;base64,…` URI, or null when it is not one. */
    public static function fromDataUri(?string $uri): ?self
    {
        $comma = $uri === null ? false : strpos($uri, ',');
        if ($uri === null || $comma === false || preg_match('#^data:(image/[a-z0-9.+-]+);base64$#i', substr($uri, 0, $comma), $matches) !== 1) {
            return null;
        }

        $base64 = substr($uri, $comma + 1);
        $bytes = base64_decode($base64, true);
        if ($bytes === false || $bytes === '') {
            return null;
        }
        $size = @getimagesizefromstring($bytes);

        return new self(
            strtolower($matches[1]),
            $base64,
            $size === false ? null : $size[0],
            $size === false ? null : $size[1],
        );
    }
}
