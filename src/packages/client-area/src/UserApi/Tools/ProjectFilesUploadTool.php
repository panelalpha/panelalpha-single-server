<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\UserApiRefusal;

/**
 * `project_files_upload`: an archive put on the server for a new files
 * project.
 */
final class ProjectFilesUploadTool extends RouteTool
{
    public const string NAME = 'project_files_upload';

    public const string ROUTE = 'client-area.projects.upload_files';

    public const string TOOLSET = 'projects';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const string SCOPE = self::ACCOUNT;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Upload a new project\'s files',
            'description' => 'Put an archive of a new project\'s files on the server; answers `remote_filepath` for project_deploy.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'service_id' => ['type' => 'integer', 'description' => 'The service, as service_list answers it.'],
                    'domain_id' => ['type' => 'integer', 'description' => 'The project the domain step made, as service_domain_create answers it (`id`).'],
                    'filename' => ['type' => 'string', 'maxLength' => 255, 'pattern' => '^[A-Za-z0-9._-]+$', 'description' => 'The archive\'s name, for example `site.zip`.'],
                    'content_base64' => ['type' => 'string', 'description' => 'The archive\'s bytes, in base64 (zip or tar.gz).'],
                ],
                'required' => ['service_id', 'domain_id', 'filename', 'content_base64'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }

    /**
     * The route reads the archive as the request body, never `content_base64`
     * (that is how the tool passes the bytes): over REST it takes a multipart
     * form with the archive as its one file, or the raw archive with the other
     * fields in the query string, as the Client Area sends it.
     */
    public static function routeBody(): array
    {
        return ['content' => 'multipart/form-data', 'properties' => [
            'service_id' => ['type' => 'integer', 'description' => 'The service, as service_list answers it.'],
            'domain_id' => ['type' => 'integer', 'description' => 'The project the domain step made, as service_domain_create answers it (`id`).'],
            'filename' => ['type' => 'string', 'maxLength' => 255, 'pattern' => '^[A-Za-z0-9._-]+$', 'description' => 'The archive\'s name, for example `site.zip`.'],
            'file' => ['type' => 'string', 'format' => 'binary', 'description' => 'The archive (zip or tar.gz), as an uploaded file. It is only stored: `POST /projects/deploy` with the `remote_filepath` this answers deploys it.'],
        ], 'required' => ['service_id', 'domain_id', 'filename', 'file']];
    }

    protected static function input(array $fields): array
    {
        return array_diff_key($fields, ['content_base64' => true]);
    }

    protected static function raw(array $fields): string
    {
        $bytes = base64_decode(Payload::string($fields['content_base64'] ?? null), true);
        if ($bytes === false) {
            throw new UserApiRefusal(422, 'Pass `content_base64` as base64.');
        }

        return $bytes;
    }
}
