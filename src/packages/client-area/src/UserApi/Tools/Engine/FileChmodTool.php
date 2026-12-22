<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Hosting\HomePath;
use PanelAlpha\ClientArea\Hosting\ServedFolders;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\NativeAnswer;
use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCall;
use PanelAlpha\ClientArea\UserApi\UserApiRefusal;
use PanelAlpha\EngineClient\Contracts\EngineResolver;

/**
 * `file_chmod`: set the mode of a file or directory, the Engine's
 * `PUT /projects/{username}/files/chmod`. The mode is the path's own; nothing
 * below it changes.
 *
 * A mode that closes a folder a site is served from takes the site down as its
 * delete would, so it is refused as the file manager refuses that.
 */
final class FileChmodTool extends EngineTool
{
    public const string NAME = 'file_chmod';

    public const string TOOLSET = 'files';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/projects/{username}/files/chmod';

    public const array BODY = [
        'path' => 'path',
        'mode' => 'mode',
    ];

    /** `%s` is the folder. */
    private const string TEXT_SERVED = '%s holds the files a domain of this project serves, and mode %s would take the site down, so nothing was changed. Use a mode that keeps the folder open to the site, such as 755 or 711.';

    /** PHP enters the folder as its owner, the web server as neither the owner nor the group: each needs its execute bit. */
    private const int SITE_NEEDS = 0101;

    public function __construct(EngineResolver $engines, private readonly ServedFolders $served)
    {
        parent::__construct($engines);
    }

    protected function call(McpToolCall $call): NativeAnswer
    {
        $mode = Payload::string($call->arguments['mode'] ?? null);
        if (self::closesFolder($mode)) {
            $this->refuseServed(self::project($call), Payload::string($call->arguments['path'] ?? null), $mode);
        }

        return parent::call($call);
    }

    private static function closesFolder(string $mode): bool
    {
        return preg_match('/^[0-7]{3,4}$/', $mode) === 1 && ((int) octdec($mode) & self::SITE_NEEDS) !== self::SITE_NEEDS;
    }

    /** @throws UserApiRefusal */
    private function refuseServed(Application $project, string $path, string $mode): void
    {
        try {
            $served = $this->served->holding($project, [HomePath::fromEngine($project, $path)]);
        } catch (ValidationException) {
            // Not a path in the home: the Engine refuses it in its own words.
            return;
        }
        if ($served !== null) {
            throw new UserApiRefusal(422, sprintf(self::TEXT_SERVED, $served, $mode));
        }
    }

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Set the mode of a file or directory',
            'description' => 'Set the mode of a file or directory',
            'inputSchema' => self::input([
                'path' => [
                    'description' => 'Example: /example.com/public_html/script.sh.',
                    'type' => 'string',
                ],
                'mode' => [
                    'description' => 'Example: 755. A mode that closes a folder a domain serves (its document root or one above it) to the site, such as 750, is refused.',
                    'type' => 'string',
                ],
            ], [
                'path',
                'mode',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
