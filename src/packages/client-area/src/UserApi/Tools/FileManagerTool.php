<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\UserApiRefusal;

/**
 * A tool of the Client Area's file manager (`/api/file-manager/*`). Paths
 * are from the project's home directory, as the file manager shows them.
 *
 * The file manager's routes answer a failure as a 2xx with
 * `result.status` `error` or `danger` and its message, which the browser
 * shows as a notice; a tool refuses with that message instead.
 */
abstract class FileManagerTool extends RouteTool
{
    /** @var string */
    public const string TOOLSET = 'files';

    /** @var string */
    public const string ACCESS = 'write';

    /**
     * The `path` of a tool that writes into a directory. The account may not
     * write to its home directory itself, so leaving `path` out is no target.
     */
    public const string WRITE_DIRECTORY = 'The directory, from the project\'s home directory, for example `example.com/public_html`. The home directory itself is read-only for the project, so pass a directory inside it.';

    /** The schema's own refusal ({@see ToolArguments}), so `path: {}` reads the same as `path: 5`. */
    public const string PATH_NOT_STRING = '`path` must be a string.';

    protected static function output(array $data): array
    {
        $result = Payload::object($data['result'] ?? null);
        if (in_array($result['status'] ?? null, ['error', 'danger'], true)) {
            throw new UserApiRefusal(422, Payload::nullableString($result['message'] ?? null) ?? 'The file manager refused the call.');
        }

        return $data;
    }

    /**
     * `path` must be a string: a GET tool sends it in the query string, which
     * drops an empty list or object, so `path: {}` would list the home directory.
     */
    protected static function input(array $fields): array
    {
        if (array_key_exists('path', $fields) && $fields['path'] !== null && ! is_string($fields['path'])) {
            throw new UserApiRefusal(422, self::PATH_NOT_STRING);
        }

        return parent::input($fields);
    }

    public static function routeOnlyFields(): array
    {
        return ['disk' => self::disk()];
    }

    /**
     * The fm SPA's `disk`: the project's files are its only one, so it may be left out.
     *
     * @return array<string, mixed>
     */
    protected static function disk(): array
    {
        return ['type' => 'string', 'enum' => ['local'], 'description' => 'The file manager\'s disk; `local`, the only one, which is also the default.'];
    }

    /**
     * @return array<string, mixed>
     */
    protected static function path(string $description): array
    {
        return ['type' => 'string', 'description' => $description];
    }
}
