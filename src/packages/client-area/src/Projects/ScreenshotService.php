<?php

namespace PanelAlpha\ClientArea\Projects;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use PanelAlpha\EngineClient\Api\ProjectsApi;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * Website screenshot: the CA embeds
 * `/instances/{id}/screenshot.jpg` in project cards, and can refresh it.
 *
 * The Engine's Lighthouse endpoint (POST /lighthouse/generate-report) gives the
 * screenshot, stored on the panel disk with a panel-owned timestamp.
 *
 * The same reports give the loading-speed card its desktop and mobile scores:
 * {@see refresh()} with `$measure` stores them after a deploy, so no page asks
 * the Engine for a score.
 */
final class ScreenshotService
{
    /** How long a capture waits for the Engine's Lighthouse run ({@see capture()}, a caller that waits for it). */
    public const int CAPTURE_TIMEOUT_SECONDS = 90;

    /**
     * How long each Lighthouse run of a refresh waits: the desktop one and the
     * mobile one. The Engine answers once Lighthouse loaded the page: about
     * 10 s for a small site, about a minute for a slow one, so the client's
     * default 30 s fails those. A refresh runs in a queued job, so it can
     * wait longer than a capture.
     */
    public const int REFRESH_TIMEOUT_SECONDS = 120;

    private const int MAX_PATH_LENGTH = 2000;

    /**
     * Refresh the stored thumbnail and record the timestamp. Returns false when
     * the Engine could not produce a report (unreachable URL, Lighthouse down,
     * a run longer than REFRESH_TIMEOUT_SECONDS). It runs in a queued job
     * ({@see \PanelAlpha\ClientArea\Jobs\Application\RefreshProjectScreenshotJob}),
     * never in a request: one run can take longer than a browser waits.
     *
     * With `$measure`, the performance scores are stored as well: the desktop
     * one from the same report, the mobile one from a second, mobile run
     * ({@see measure()}). Without it the thumbnail alone changes.
     *
     * `$quiet` leaves an Engine failure unreported: the daily measurement of
     * projects without scores retries a site that is down on a later day,
     * so its failures are expected, not news.
     *
     * A refused Lighthouse request (422 "not a domain hosted on this engine")
     * means the project was deleted while the job waited; the job ends quietly.
     */
    public function refresh(Application $application, bool $measure = false, bool $quiet = false): bool
    {
        try {
            $report = $this->report($application, $application->siteUrl(), desktop: true, timeout: self::REFRESH_TIMEOUT_SECONDS);
        } catch (EngineException|EngineValidationException $e) {
            if (! $quiet) {
                report($e);
            }

            return false;
        }

        $screenshot = $this->finalScreenshot($report);
        if ($screenshot === null) {
            return false;
        }

        $disk = Storage::disk($this->disk());
        $disk->put($this->pngPath($application), $screenshot);
        $disk->put($this->jpgPath($application), $this->toBinary($screenshot));

        $fill = ['screenshot_time' => now()->timestamp];
        if ($measure) {
            $scores = $this->measure($application, $report, $quiet);
            if ($scores !== null) {
                $fill['performance_score'] = $scores;
            }
        }
        $application->forceFill($fill)->save();

        return true;
    }

    /**
     * The desktop score of the report, and the mobile score of a mobile run.
     * Null when the desktop run did not measure the site itself, so the
     * scores stored before stay: a runtime error, no score, or a page that
     * answered an error status (Lighthouse scores an error page as well). A
     * mobile run that fails leaves its score null.
     *
     * @param  array<string, mixed>  $desktopReport  a full Lighthouse result
     * @return array{desktop: float, mobile: float|null}|null
     */
    private function measure(Application $application, array $desktopReport, bool $quiet): ?array
    {
        $desktop = self::performanceScore($desktopReport);
        $status = PageScreenshot::fromReport($application->siteUrl(), true, $desktopReport)->statusCode;
        if ($desktop === null || ($status !== null && $status >= 400)) {
            return null;
        }

        try {
            $mobileReport = (new ProjectsApi($application->engine()->withTimeout(self::REFRESH_TIMEOUT_SECONDS)))
                ->lighthouseReport($application->siteUrl(), desktop: false, summary: true);
            $mobile = self::performanceScore($mobileReport);
        } catch (EngineException|EngineValidationException $e) {
            if (! $quiet) {
                report($e);
            }
            $mobile = null;
        }

        return ['desktop' => $desktop, 'mobile' => $mobile];
    }

    /**
     * A report's performance category score (0..1)
     * (`lighthouseResult.categories.performance.score`); null after a runtime
     * error or without a score. The Engine runs only that category
     * (root-broker `--only-categories=performance`); a full report and a
     * `summary` one both carry it.
     *
     * @param  array<string, mixed>  $report
     */
    public static function performanceScore(array $report): ?float
    {
        $error = Payload::object($report['runtimeError'] ?? null);
        if ($error !== [] && Payload::nullableString($error['code'] ?? null) !== 'NO_ERROR') {
            return null;
        }
        $categories = Payload::object($report['categories'] ?? null);

        return PerformanceScore::of(Payload::object($categories['performance'] ?? null)['score'] ?? null);
    }

    /**
     * A fresh screenshot of one page of the project, for a caller that shows
     * it: the Lighthouse run `refresh()` makes, on any path of the project's
     * main domain, desktop or mobile.
     * Nothing is stored and the thumbnail stays as it is. The Engine answers
     * once Lighthouse loaded the page (10-20 s for a small site), so the call
     * waits up to CAPTURE_TIMEOUT_SECONDS.
     *
     * @param  string  $path  the page's path on the main domain, with its query: `/`, `/menu?lang=en`
     * @return PageScreenshot|null null for a path that is not one ({@see self::pageUrl()})
     *
     * @throws EngineValidationException the Engine refused the page (422: it redirected off the Engine's domains)
     * @throws EngineException Lighthouse is disabled (409) or failed (502), or the Engine is down
     */
    public function capture(Application $application, string $path = '/', bool $desktop = true): ?PageScreenshot
    {
        $url = self::pageUrl($application, $path);
        if ($url === null) {
            return null;
        }

        return PageScreenshot::fromReport($url, $desktop, $this->report($application, $url, $desktop, self::CAPTURE_TIMEOUT_SECONDS));
    }

    /**
     * The URL of a page on the project's main domain: a path that starts with
     * one `/` and carries no whitespace, control character or backslash, so
     * the host stays the project's. Null without a domain or for another path.
     */
    public static function pageUrl(Application $application, string $path): ?string
    {
        $base = $application->url();
        if ($base === ''
            || strlen($path) > self::MAX_PATH_LENGTH
            || ! str_starts_with($path, '/')
            || str_starts_with($path, '//')
            || preg_match('/[\\\\\s\x00-\x1f\x7f]/', $path) === 1
        ) {
            return null;
        }

        $url = $base.$path;
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) && strtolower($host) === strtolower((string) $application->domain) ? $url : null;
    }

    /**
     * The `screenshot.jpg` answer: the stored JPG, or a 1x1 GIF so a card never
     * shows a broken image. The JPG carries an ETag and its Last-Modified, so a
     * browser that has this picture gets a 304 instead of every list
     * reloading each card's picture through PHP.
     */
    public function jpgResponse(Application $application, Request $request, string $cacheControl): Response
    {
        $disk = Storage::disk($this->disk());
        $path = $this->jpgPath($application);
        if (! $disk->exists($path)) {
            // 1x1 transparent GIF, exactly as the old panel.
            return new Response((string) hex2bin('4749463839610100010000000021f90401000000002c00000000010001000002010000'), 200, [
                'Content-Type' => 'image/gif',
                'Cache-Control' => $cacheControl,
            ]);
        }

        $modified = $disk->lastModified($path);
        $response = new Response('', 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => $cacheControl]);
        $response->setEtag(dechex($modified).'-'.dechex($disk->size($path)));
        $response->setLastModified(Carbon::createFromTimestamp($modified));
        if ($response->isNotModified($request)) {
            return $response;
        }

        return $response->setContent((string) $disk->get($path));
    }

    /**
     * The stored JPG bytes, or null when none exists yet.
     */
    public function jpg(Application $application): ?string
    {
        $disk = Storage::disk($this->disk());
        $path = $this->jpgPath($application);

        return $disk->exists($path) ? $disk->get($path) : null;
    }

    /**
     * A full Lighthouse report of the URL from the project's Engine, waiting
     * up to `$timeout` seconds for it.
     *
     * @return array<string, mixed>
     *
     * @throws EngineException
     */
    private function report(Application $application, string $url, bool $desktop, int $timeout): array
    {
        return (new ProjectsApi($application->engine()->withTimeout($timeout)))
            ->lighthouseReport($url, desktop: $desktop, summary: false);
    }

    /**
     * The Lighthouse final-screenshot data URI (`data:image/...;base64,...`).
     *
     * @param  array<string, mixed>  $report  Lighthouse result
     */
    private function finalScreenshot(array $report): ?string
    {
        $audits = Payload::object($report['audits'] ?? null);
        $final = Payload::object($audits['final-screenshot'] ?? null);
        $details = Payload::object($final['details'] ?? null);
        $data = Payload::nullableString($details['data'] ?? null);

        return $data !== null && str_starts_with($data, 'data:') ? $data : null;
    }

    private function toBinary(string $dataUri): string
    {
        $comma = strpos($dataUri, ',');

        return $comma === false ? '' : (string) base64_decode(substr($dataUri, $comma + 1), true);
    }

    private function pngPath(Application $application): string
    {
        return 'screenshots/'.$application->id;
    }

    private function jpgPath(Application $application): string
    {
        return 'screenshots/'.$application->id.'.jpg';
    }

    private function disk(): string
    {
        // A private disk, served through the authorised route.
        return Payload::string(config('client-area.screenshot_disk', 'local'));
    }
}
