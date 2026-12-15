<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

use PanelAlpha\ClientArea\Support\Payload;

/**
 * `file_write`: a file of a project written with the text the call passes,
 * as the file manager's editor saves it (made when it is not there yet).
 */
final class FileWriteTool extends FileManagerTool
{
    public const string NAME = 'file_write';

    public const string ROUTE = 'client-area.file_manager.update_file';

    public const string METHOD = 'POST';

    public const array FIELDS = ['name' => 'file'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Write a file',
            'description' => 'Write a text file in a project, replacing what it held; the file is made when it is not there.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'path' => self::path('The directory, from the project\'s home directory; leave it out for the home directory itself.'),
                    'file' => ['type' => 'string', 'description' => 'The file\'s name in that directory.'],
                    'content' => ['type' => 'string', 'description' => 'The whole text of the file.'],
                ],
                'required' => ['name', 'file', 'content'],
            ],
            'annotations' => self::annotations(),
        ];
    }

    public static function routeBody(): array
    {
        return ['content' => 'multipart/form-data', 'properties' => [
            'disk' => self::disk(),
            'path' => self::path('The directory, from the project\'s home directory; leave it out for the home directory itself.'),
            'name' => ['type' => 'string', 'description' => 'The file\'s name in that directory.'],
            'file' => ['type' => 'string', 'format' => 'binary', 'description' => 'The file\'s whole new content, as an uploaded file.'],
            'mtime' => ['type' => 'integer', 'description' => 'The file\'s modification time (Unix seconds) when you read it: a file changed since is not written and the answer is 409.'],
        ], 'required' => ['name', 'file']];
    }

    protected static function input(array $fields): array
    {
        return array_diff_key($fields, ['content' => true]);
    }

    protected static function uploads(array $fields): array
    {
        return ['file' => self::upload(Payload::string($fields['name'] ?? null), Payload::string($fields['content'] ?? null))];
    }
}
