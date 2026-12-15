<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\UserApiRefusal;

/**
 * `file_upload`: files uploaded to a directory of a project, as the file
 * manager uploads them: text as it is, any other bytes in base64.
 */
final class FileUploadTool extends FileManagerTool
{
    public const string NAME = 'file_upload';

    public const string ROUTE = 'client-area.file_manager.upload';

    public const string METHOD = 'POST';

    public const string OVERWRITE_NOT_BOOLEAN = 'Pass `overwrite` as true or false.';

    /** The file manager's `notAllUploaded` warning in the tool's words. */
    public const string NOT_ALL_UPLOADED = 'Not every file was uploaded: a file of the same name is already in the directory (pass `overwrite: true` to replace it), or a file could not be written. List the directory to see which files are there.';

    /** `%s` is the names of the files skipped because the directory already has them. */
    public const string NOT_UPLOADED_EXISTS = 'Not uploaded: %s. A file of the same name is already in the directory: pass `overwrite: true` to replace it.';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Upload files',
            'description' => 'Upload files to a directory of a project: each with `content` (text) or `content_base64` (any bytes).',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'path' => self::path('The directory, from the project\'s home directory; leave it out for the home directory itself.'),
                    'uploads' => ['type' => 'array', 'minItems' => 1, 'description' => 'The files.', 'items' => ['type' => 'object', 'properties' => ['file' => ['type' => 'string', 'description' => 'The file\'s name.'], 'content' => ['type' => 'string'], 'content_base64' => ['type' => 'string']], 'required' => ['file']]],
                    'overwrite' => ['type' => 'boolean', 'description' => 'True to replace files of the same name.'],
                ],
                'required' => ['name', 'uploads'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }

    public static function routeBody(): array
    {
        return ['content' => 'multipart/form-data', 'properties' => [
            'disk' => self::disk(),
            'path' => self::path('The directory, from the project\'s home directory; leave it out for the home directory itself.'),
            'files[]' => ['type' => 'array', 'items' => ['type' => 'string', 'format' => 'binary'], 'description' => 'The files.'],
            'names[]' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Each file\'s name, in the order of `files[]`.'],
            'overwrite' => ['type' => 'string', 'enum' => ['0', '1'], 'description' => '`1` replaces files of the same name.'],
        ], 'required' => ['files[]', 'names[]']];
    }

    protected static function input(array $fields): array
    {
        // Only a JSON boolean is a choice; `"true"`, `1` or `"false"` would read as false.
        if (array_key_exists('overwrite', $fields) && $fields['overwrite'] !== null && ! is_bool($fields['overwrite'])) {
            throw new UserApiRefusal(422, self::OVERWRITE_NOT_BOOLEAN);
        }
        $fields = parent::input($fields);
        $names = array_map(static fn (array $upload): string => Payload::string($upload['file'] ?? null), Payload::objects($fields['uploads'] ?? null));

        return [
            ...array_diff_key($fields, ['uploads' => true, 'overwrite' => true]),
            'names' => $names,
            'overwrite' => ($fields['overwrite'] ?? false) === true ? '1' : '0',
        ];
    }

    /**
     * The file manager answers a skipped or unwritten file with its
     * `warning` `notAllUploaded`, which the browser shows as a notice; a
     * tool call that left a file unwritten is not a success.
     */
    protected static function output(array $data): array
    {
        $result = Payload::object($data['result'] ?? null);
        if (($result['status'] ?? null) === 'warning') {
            // The browser's text tells a person to choose Overwrite; the tool names its own argument.
            $skipped = Payload::strings($data['skipped'] ?? null);
            if ($skipped !== []) {
                throw new UserApiRefusal(422, sprintf(self::NOT_UPLOADED_EXISTS, implode(', ', $skipped)));
            }
            // A warning with its own text (a full disk naming the files it stopped) says more than the generic one.
            $message = Payload::nullableString($result['message'] ?? null);
            throw new UserApiRefusal(422, $message === null || $message === '' || $message === 'notAllUploaded' ? self::NOT_ALL_UPLOADED : $message);
        }

        return parent::output($data);
    }

    protected static function uploads(array $fields): array
    {
        $files = [];
        foreach (Payload::objects($fields['uploads'] ?? null) as $upload) {
            $base64 = Payload::nullableString($upload['content_base64'] ?? null);
            $bytes = $base64 === null ? Payload::string($upload['content'] ?? null) : base64_decode($base64, true);
            if ($bytes === false) {
                throw new UserApiRefusal(422, 'Pass `content_base64` as base64.');
            }
            $files[] = self::upload(Payload::string($upload['file'] ?? null), $bytes);
        }

        return ['files' => $files];
    }
}
