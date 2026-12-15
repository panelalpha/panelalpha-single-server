<?php

namespace PanelAlpha\AiConsole\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Tools\Request;
use PanelAlpha\AiConsole\Files\ConsoleFiles;
use PanelAlpha\AiConsole\Vision\Vision;
use PanelAlpha\ClientArea\Contracts\AccessResolver;
use PanelAlpha\ClientArea\Contracts\ApplicationRepository;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\PageImage;
use PanelAlpha\ClientArea\Projects\PageScreenshot;
use PanelAlpha\ClientArea\Projects\ScreenshotService;
use PanelAlpha\ClientArea\Support\EngineErrors;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;

/**
 * `panel_site_preview`: a fresh screenshot of a page of one of the user's
 * projects, taken with the thumbnail's capture (`ScreenshotService::capture()`)
 * without changing the thumbnail. The page is always one of the user's own
 * projects (with the `general.refresh_thumbnail` privilege), never a URL the
 * model names on another host.
 *
 * The image is kept with the conversation's files and named by an
 * `[image:<name>]` marker after the JSON; the model sees it in its next step
 * when {@see Vision} allows (`ShowToolImages`).
 */
final class SitePreview extends PanelTool
{
    /** The privilege of the thumbnail refresh, the same Lighthouse capture (`routes/api.php`). */
    public const string PRIVILEGE = 'general.refresh_thumbnail';

    public const string NO_PRIVILEGE = 'You do not have permission to take screenshots of this project.';

    public const string NO_DOMAIN = 'This project has no address yet: wait for its create task, then try again.';

    public const string BAD_PATH = 'The path must be a page of the project\'s own address, starting with "/" (e.g. "/menu"), without spaces or backslashes.';

    public const string NO_IMAGE = 'The Engine loaded the page but answered no screenshot.';

    public const string NOT_KEPT = 'The screenshot was taken but the console could not keep it to show the user.';

    public const string DISABLED = 'Screenshots are turned off on this Engine (its Lighthouse service is disabled).';

    public const string SHOWN = 'The console shows this screenshot to the user under this call. You cannot see the image yourself: '
        .'do not claim what it shows. Point the user to it and ask whether it looks the way they want.';

    public const string SEEN = 'The console shows this screenshot to the user under this call, and it is attached for you in your next '
        .'step: look at it, check that the page looks the way it should, and fix what is broken before you answer.';

    public function name(): string
    {
        return self::PREFIX.'site_preview';
    }

    public function description(): string
    {
        return 'Take a fresh screenshot of a page of one of your projects as it is live now and show it to the user in the '
            .'chat. Call it after you deployed a site or changed how it looks. Pass the project (its Engine name, its '
            .'domain or a URL on its domain) and optionally a path ("/menu") and the viewport (desktop or mobile). It takes '
            .'10-30 seconds. Answers the URL it captured, the HTTP status of the page and the final URL after redirects; the '
            .'user sees the image, and you see it too when its note says it is attached.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'project' => $schema->string()->description('The project: its Engine name (as project_list and the panel create tools answer it), its domain, or a URL on its domain.')->required(),
            'path' => $schema->string()->description('The page to capture, a path on the project\'s address such as "/menu" or "/blog?page=2". Default "/" (or the path of the URL in project).'),
            'viewport' => $schema->string()->enum(['desktop', 'mobile'])->description('desktop (default, 1350 px wide) or mobile (a phone).'),
            'full_page' => $schema->boolean()->description('true (default): the whole page from top to bottom; false: only its first screen, a small image.'),
        ];
    }

    protected function run(Request $request): array
    {
        $params = $request->validate([
            'project' => ['required', 'string', 'max:2048'],
            'path' => ['nullable', 'string', 'max:2000'],
            'viewport' => ['nullable', 'string', 'in:desktop,mobile'],
            'full_page' => ['nullable', 'boolean'],
        ]);

        [$application, $urlPath] = $this->project(Payload::string($params['project'] ?? null));
        if (! app(AccessResolver::class)->allows($this->user, $application, self::PRIVILEGE)) {
            throw ValidationException::withMessages(['project' => [self::NO_PRIVILEGE]]);
        }
        if ($application->url() === '') {
            throw ValidationException::withMessages(['project' => [self::NO_DOMAIN]]);
        }

        $path = Payload::nullableString($params['path'] ?? null) ?? $urlPath ?? '/';
        $path = $path === '' ? '/' : $path;
        $url = ScreenshotService::pageUrl($application, $path);
        if ($url === null) {
            throw ValidationException::withMessages(['path' => [self::BAD_PATH]]);
        }

        $desktop = ($params['viewport'] ?? 'desktop') !== 'mobile';
        try {
            $shot = app(ScreenshotService::class)->capture($application, $path, $desktop);
        } catch (EngineValidationException $e) {
            // The Engine's refusal: a page that redirected off its domains.
            return ['error' => EngineErrors::validation($e)->getMessage(), 'url' => $url];
        } catch (EngineRequestException $e) {
            if ($e->engineStatus === 409) {
                return ['error' => self::DISABLED, 'url' => $url];
            }
            report($e);

            return ['error' => 'The Engine could not take the screenshot: '.EngineErrors::message($e), 'url' => $url];
        }
        if ($shot === null) {
            throw ValidationException::withMessages(['path' => [self::BAD_PATH]]);
        }

        return $this->answer($application, $shot, ($params['full_page'] ?? true) !== false);
    }

    /**
     * The user's project the model named, and the path of a URL it named.
     *
     * @return array{0: Application, 1: ?string}
     *
     * @throws ModelNotFoundException a project that is not one of the user's
     */
    private function project(string $named): array
    {
        $named = trim($named);
        $host = null;
        $path = null;
        if (str_contains($named, '/') || str_contains($named, '.')) {
            $parts = parse_url(str_contains($named, '://') ? $named : 'https://'.$named);
            $host = is_array($parts) && in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) ? self::host($parts['host'] ?? '') : null;
            if (is_array($parts) && isset($parts['path'])) {
                $path = $parts['path'].(isset($parts['query']) ? '?'.$parts['query'] : '');
            }
        }

        // The mirror first; a project the panel has not mirrored yet after one Engine sync.
        foreach ([false, true] as $refresh) {
            $found = $this->find(app(ApplicationRepository::class)->forUser($this->user, $refresh)->all(), $named, $host);
            if ($found !== null) {
                return [$found, $path];
            }
        }

        throw new ModelNotFoundException;
    }

    /**
     * @param  array<array-key, Application>  $applications
     */
    private function find(array $applications, string $named, ?string $host): ?Application
    {
        foreach ($applications as $application) {
            if ($application->engine_username === $named) {
                return $application;
            }
        }
        if ($host === null) {
            return null;
        }
        foreach ($applications as $application) {
            if ($host === self::host((string) $application->domain)) {
                return $application;
            }
        }

        return null;
    }

    /** A host as the projects are matched by it: lowercase, without a trailing dot or a leading `www.`. */
    private static function host(string $host): string
    {
        $host = strtolower(rtrim($host, '.'));

        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }

    /**
     * The JSON the model reads, with the image kept for the user: the whole
     * page, else (none, or too large to keep) its first screen.
     *
     * @return array<string, mixed>
     */
    private function answer(Application $application, PageScreenshot $shot, bool $fullPage): array
    {
        $images = $fullPage ? ['full_page' => $shot->fullPage, 'first_screen' => $shot->firstScreen] : ['first_screen' => $shot->firstScreen];
        $kept = null;
        $taken = false;
        $conversationId = $this->grants?->conversationId;
        foreach ($images as $kind => $image) {
            if (! $image instanceof PageImage) {
                continue;
            }
            $taken = true;
            $name = $conversationId === null ? null : app(ConsoleFiles::class)->storeToolImage($conversationId, $image->base64, $image->mimeType);
            if ($name !== null) {
                $this->show($name);
                $kept = ['image' => $kind, 'width' => $image->width, 'height' => $image->height];

                break;
            }
        }

        $answer = [
            'project' => $application->engine_username,
            'url' => $shot->url,
            'final_url' => $shot->finalUrl,
            'status_code' => $shot->statusCode,
            'viewport' => $shot->desktop ? 'desktop' : 'mobile',
        ];
        if ($shot->runtimeError !== null) {
            $answer['page_error'] = $shot->runtimeError;
        }
        if ($shot->warnings !== []) {
            $answer['warnings'] = $shot->warnings;
        }
        if ($kept === null) {
            return ['error' => $taken ? self::NOT_KEPT : self::NO_IMAGE, ...$answer];
        }

        return [...$answer, ...$kept, 'shown_to_user' => true, 'note' => app(Vision::class)->seesImages() ? self::SEEN : self::SHOWN];
    }
}
