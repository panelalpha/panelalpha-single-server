<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Hosting\FileNameLock;
use PanelAlpha\ClientArea\Hosting\HomePath;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\NativeAnswer;
use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCall;
use PanelAlpha\ClientArea\UserApi\UserApiRefusal;
use PanelAlpha\EngineClient\Api\FilesApi;
use PanelAlpha\EngineClient\Contracts\EngineResolver;

/**
 * `file_fetch`: fetch an http or https URL into the project, the Engine's
 * `POST /projects/{username}/files/fetch`. The Engine replaces a file of the same
 * name, so one is refused here first unless the call passes `overwrite`, as an
 * upload is.
 */
final class FileFetchTool extends EngineTool
{
    public const string NAME = 'file_fetch';

    public const string TOOLSET = 'files';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/projects/{username}/files/fetch';

    public const int ENGINE_TIMEOUT_SECONDS = 50;

    public const array BODY = [
        'url' => 'url',
        'path' => 'path',
        'filename' => 'filename',
    ];

    /** `%s` is the file's name; the browser has a field for another one, a key's call the argument. */
    private const string TEXT_EXISTS = 'A file or folder named %s is already in this folder, so nothing was downloaded. ';

    private const string HINT_BROWSER = 'Choose another file name, or delete it first.';

    private const string HINT_KEY = 'Pass `overwrite: true` to replace a file, or another `filename`.';

    public function __construct(EngineResolver $engines, private readonly FileNameLock $names)
    {
        parent::__construct($engines);
    }

    protected function call(McpToolCall $call): NativeAnswer
    {
        $project = self::project($call);
        $target = self::targetFile($project, $call->arguments);
        if ($target === null) {
            return parent::call($call);
        }

        try {
            return $this->names->inTurn($project->id, $target, function () use ($call, $project, $target): NativeAnswer {
                if (($call->arguments['overwrite'] ?? null) !== true) {
                    $this->refuseExisting($call, $project, $target);
                }

                return parent::call($call);
            });
        } catch (LockTimeoutException) {
            throw new UserApiRefusal(409, 'Another change to a file of that name is still running, so nothing was downloaded. Try again in a moment.');
        }
    }

    /** @throws UserApiRefusal */
    private function refuseExisting(McpToolCall $call, Application $project, string $target): void
    {
        if ((new FilesApi($project->engine()))->exists($project->engineProject(), $target)['exists']) {
            throw new UserApiRefusal(422, sprintf(self::TEXT_EXISTS, basename($target)).($call->token === null ? self::HINT_BROWSER : self::HINT_KEY));
        }
    }

    /**
     * The home-relative path the Engine writes to: the name it takes from the URL when none is given. Null for a path or
     * name the Engine refuses, which it does in its own words.
     *
     * @param  array<string, mixed>  $arguments
     */
    private static function targetFile(Application $project, array $arguments): ?string
    {
        $name = Payload::nullableString($arguments['filename'] ?? null)
            ?? basename((string) parse_url(Payload::string($arguments['url'] ?? null), PHP_URL_PATH));
        if (in_array($name, ['', '.', '..'], true) || str_contains($name, '/')) {
            return null;
        }

        try {
            return HomePath::normalize(ltrim(HomePath::fromEngine($project, Payload::string($arguments['path'] ?? null)).'/'.$name, '/'));
        } catch (ValidationException) {
            return null;
        }
    }

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Fetch an http or https URL into the project',
            'description' => 'Download an http(s) URL into the project as the account. The engine fetches it itself, so it refuses a URL whose host resolves to an internal address (loopback, link-local, a private or reserved range, the Docker and tenant networks) or that redirects to one; a private range is allowed only when the server\'s operator allows it. A refused URL, a download that fails (the name cannot be resolved, no connection, a timeout, an HTTP error, TLS) and a file the account cannot write each answer a 4xx whose `message` says why. A name that is already in the directory is refused unless `overwrite` is true.',
            'inputSchema' => self::input([
                'url' => [
                    'description' => 'Example: https://example.com/plugin.zip.',
                    'type' => 'string',
                ],
                'path' => [
                    'description' => 'Example: /example.com/public_html.',
                    'type' => 'string',
                ],
                'filename' => [
                    'description' => 'The name to save it under; left out, the last part of the URL\'s path. Example: plugin.zip.',
                    'type' => 'string',
                ],
                'overwrite' => [
                    'description' => 'True to replace a file of the same name.',
                    'type' => 'boolean',
                ],
            ], [
                'url',
                'path',
            ]),
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
