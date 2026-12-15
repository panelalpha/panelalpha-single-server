<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\UserApiRefusal;

/**
 * `file_contents`: one file of a project: its text, or its bytes in base64
 * when it is not text. An image comes as the file manager previews it.
 *
 * A file over {@see MAX_BYTES} is refused rather than answered whole: a 5 MB
 * log filled the client's context in one result, while the Engine's own MCP
 * keeps a result under 256 KB. `file_download` reads any file in windows.
 */
final class FileContentsTool extends FileManagerTool
{
    public const string NAME = 'file_contents';

    /** 192 KiB, so even the base64 answer of a binary file stays within 256 KiB. */
    public const int MAX_BYTES = 192 * 1024;

    public const string TOO_LARGE = 'The file is %d bytes; file_contents answers files of at most %d bytes. Read it in pieces with file_download (`path`, then `offset` and `length`, following `next_offset` while `more` is true).';

    public const string ROUTE = 'client-area.file_manager.preview';

    public const string ACCESS = 'secret';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read a file',
            'description' => 'Read one file of a project of at most 196608 bytes (192 KiB): `content` when it is text, `content_base64` otherwise. A larger file is refused; read it in pieces with file_download.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'path' => self::path('The file, from the project\'s home directory, for example `example.com/public_html/index.php`.'),
                ],
                'required' => ['name', 'path'],
            ],
            'annotations' => self::annotations(),
        ];
    }

    /**
     * The preview's `data:` address as the file's text, or its bytes in
     * base64 when they are not UTF-8.
     */
    protected static function output(array $data): array
    {
        $data = parent::output($data);
        $image = Payload::string($data['image'] ?? null);
        if (preg_match('#^data:([^;,]*);base64,(.*)$#s', $image, $match) !== 1) {
            throw new UserApiRefusal(502, 'The file manager answered no file.');
        }
        $bytes = (string) base64_decode($match[2], true);
        if (strlen($bytes) > self::MAX_BYTES) {
            throw new UserApiRefusal(422, sprintf(self::TOO_LARGE, strlen($bytes), self::MAX_BYTES));
        }

        return mb_check_encoding($bytes, 'UTF-8')
            ? ['mime' => $match[1], 'content' => $bytes]
            : ['mime' => $match[1], 'content_base64' => $match[2]];
    }
}
