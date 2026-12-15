<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\UserApiRefusal;

/**
 * `project_deploy_upload`: an archive put on the server to redeploy a files
 * project with.
 */
final class ProjectDeployUploadTool extends RouteTool
{
    public const string NAME = 'project_deploy_upload';

    public const string ROUTE = 'client-area.projects.deploy.upload';

    public const string TOOLSET = 'deploys';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Upload files to redeploy',
            'description' => 'Put an archive on the server to redeploy a files project with; pass the `remote_filepath` it answers to project_rebuild.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'filename' => ['type' => 'string', 'maxLength' => 255, 'description' => 'The archive\'s name, for example `site.zip`.'],
                    'deploy_staging' => ['type' => 'boolean', 'description' => 'True for the project\'s staging copy.'],
                    'content_base64' => ['type' => 'string', 'description' => 'The archive\'s bytes, in base64 (zip or tar.gz).'],
                ],
                'required' => ['name', 'filename', 'content_base64'],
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
            'filename' => ['type' => 'string', 'maxLength' => 255, 'description' => 'The archive\'s name, for example `site.zip`.'],
            'deploy_staging' => ['type' => 'boolean', 'description' => 'True for the project\'s staging copy.'],
            'file' => ['type' => 'string', 'format' => 'binary', 'description' => 'The archive (zip or tar.gz), as an uploaded file. Pass the `remote_filepath` this answers to the redeploy.'],
        ], 'required' => ['filename', 'file']];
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
