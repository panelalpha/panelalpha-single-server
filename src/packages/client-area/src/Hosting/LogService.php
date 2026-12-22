<?php

namespace PanelAlpha\ClientArea\Hosting;

use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\Response;
use Illuminate\Validation\ValidationException;
use PanelAlpha\EngineClient\Api\FilesApi;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;
use Psr\Http\Message\StreamInterface;

/**
 * Webserver / PHP / WordPress log readers for one project.
 *
 * The Engine serves the domain's log files; the panel shapes the CA's
 * `{name, plain_text, size}` list and reads/downloads files. PHP logs come
 * from the Engine's `php/error-log` for every project kind; WordPress
 * debug.log is read from the install's `wp-content/debug.log`.
 */
final class LogService
{
    public function __construct(private readonly DocumentRootResolver $documentRoot) {}

    private const PREVIEW_BYTES = 50 * 1024;

    /**
     * Lines the PHP log view asks for; the old view showed the last
     * PREVIEW_BYTES of the file, which the result is still capped to.
     */
    public const int PHP_LOG_VIEW_LINES = 1000;

    /** The PHP log's name on the Engine's list of a classic project. */
    private const PHP_LOG_FILE = 'php_error.log';

    /** Lines a container project's PHP log download carries: the Engine's maximum (`PhpErrorLogRequest`). */
    public const int PHP_LOG_DOWNLOAD_LINES = 5000;

    private function api(Application $application): FilesApi
    {
        return new FilesApi($application->engine());
    }

    /**
     * @return list<array{name: string, plain_text: bool, size: int|null}>
     */
    public function webserverLogFiles(Application $application): array
    {
        $files = $this->api($application)->logFiles($application->engineProject(), (string) $application->domain);

        $mapped = array_map(fn (array $file) => [
            'name' => Payload::string($file['file'] ?? ''),
            'plain_text' => $this->isPlainText(Payload::string($file['file'] ?? '')),
            'size' => Payload::int($file['size'] ?? null),
        ], $files);

        // Plain-text files first (old collection sort).
        usort($mapped, static fn (array $a, array $b) => ($b['plain_text'] <=> $a['plain_text']));

        return $mapped;
    }

    public function webserverLog(Application $application, string $filename): string
    {
        $this->assertFilename($filename);

        // Log bytes are not guaranteed UTF-8 and one bad byte would fail the
        // JSON answer, so they are scrubbed as the paged read does.
        return mb_scrub($this->api($application)->logFileContents(
            $application->engineProject(),
            (string) $application->domain,
            $filename,
            self::PREVIEW_BYTES,
        ), 'UTF-8');
    }

    /**
     * One page of a webserver log file for the paged view (`LogWindow`): the
     * size comes from the Engine's list, the bytes from one `Range` read. A file
     * the list does not hold is a 404, a page past the last one a 422 on `page`,
     * and an Engine 416 (the file shrank since the list) a 409.
     *
     * @return array{lines: list<string>, page: int, pages: int, size: int|null, window: int}
     */
    public function webserverLogPage(Application $application, string $filename, int $page, ?int $size): array
    {
        $this->assertFilename($filename);

        $api = $this->api($application);
        $project = $application->engineProject();
        $domain = (string) $application->domain;

        $fileSize = $this->listedFileSize($api->logFiles($project, $domain), $filename);
        abort_if($fileSize === null, 404, 'Log file not found.');

        return $this->logPage($page, $size, $fileSize, static fn (int $first, int $last): string => $api->logFileRange($project, $domain, $filename, $first, $last));
    }

    /**
     * One page of the PHP error log for the paged view. A classic project lists
     * `php_error.log` with the Engine's log files, so it pages like a webserver
     * log. A dind project has no such file: its Engine tail is the only page,
     * and a later page is a 422 like a page past the end.
     *
     * @return array{lines: list<string>, page: int, pages: int, size: int|null, window: int}
     */
    public function phpLogPage(Application $application, int $page, ?int $size): array
    {
        $api = $this->api($application);
        $project = $application->engineProject();
        $domain = (string) $application->domain;

        $fileSize = $this->listedFileSize($api->logFiles($project, $domain), self::PHP_LOG_FILE);
        if ($fileSize !== null) {
            return $this->logPage($page, $size, $fileSize, static fn (int $first, int $last): string => $api->logFileRange($project, $domain, self::PHP_LOG_FILE, $first, $last));
        }

        if ($page > 1) {
            throw ValidationException::withMessages(['page' => ['The page is past the end of the log.']]);
        }

        return [
            'lines' => array_map(static fn (string $line): string => mb_scrub($line, 'UTF-8'), $api->phpErrorLog($project, self::PHP_LOG_VIEW_LINES)),
            'page' => 1,
            'pages' => 1,
            'size' => null,
            'window' => LogWindow::WINDOW,
        ];
    }

    /**
     * @param  callable(int, int): string  $read  reads bytes `first..last` of the file
     * @return array{lines: list<string>, page: int, pages: int, size: int|null, window: int}
     */
    private function logPage(int $page, ?int $size, int $fileSize, callable $read): array
    {
        try {
            $window = LogWindow::for($fileSize, $size, $page);
        } catch (\OutOfRangeException) {
            throw ValidationException::withMessages(['page' => ['The page is past the end of the log.']]);
        }

        $bytes = '';
        if ($window->hasBytes()) {
            try {
                $bytes = $read($window->readFirst, $window->readLast);
            } catch (EngineRequestException $e) {
                if ($e->engineStatus !== 416) {
                    throw $e;
                }

                abort(409, 'The log file changed while it was read. Load the first page again.');
            }
        }

        return [
            // Log lines are not guaranteed UTF-8; a bad byte must not break the JSON.
            'lines' => array_map(static fn (string $line): string => mb_scrub($line, 'UTF-8'), $window->lines($bytes)),
            'page' => $page,
            'pages' => $window->pages,
            'size' => $window->size,
            'window' => LogWindow::WINDOW,
        ];
    }

    /**
     * The size the Engine's list gives the file; null when the list does not
     * hold it.
     *
     * @param  list<array<string, mixed>>  $files
     */
    private function listedFileSize(array $files, string $filename): ?int
    {
        foreach ($files as $file) {
            if (Payload::string($file['file'] ?? '') === $filename) {
                return Payload::int($file['size'] ?? null) ?? 0;
            }
        }

        return null;
    }

    /**
     * @param  callable(StreamInterface, Response): void  $sink
     */
    public function streamWebserverLog(Application $application, string $filename, callable $sink): void
    {
        $this->assertFilename($filename);

        $this->api($application)->streamLogFile($application->engineProject(), (string) $application->domain, $filename, $sink);
    }

    /**
     * Open the log file's Engine stream without sending panel headers, so the
     * download answers the Engine's own 404/503 instead of an empty 200.
     */
    public function openWebserverLogStream(Application $application, string $filename): StreamInterface
    {
        $this->assertFilename($filename);

        return $this->api($application)->openLogFileStream($application->engineProject(), (string) $application->domain, $filename);
    }

    /**
     * The PHP log view: the CA shows `data` as text, so the Engine's lines are
     * joined back into the log's own text and capped to the preview size. An
     * empty log is `''`.
     */
    public function phpLog(Application $application): string
    {
        // A line's bytes, or the cut, can split a character.
        return mb_scrub(substr($this->phpLogText($application, self::PHP_LOG_VIEW_LINES), -self::PREVIEW_BYTES), 'UTF-8');
    }

    /**
     * The PHP log download (`php_error.log`): a classic project's whole file. A
     * container project has no such file, only the newest lines of its output.
     * Opened before the response is sent, so a down Engine still answers
     * 503/404 instead of an empty 200.
     */
    public function openPhpLogStream(Application $application): StreamInterface
    {
        $files = $this->api($application)->logFiles($application->engineProject(), (string) $application->domain);

        return $this->listedFileSize($files, self::PHP_LOG_FILE) === null
            ? Utils::streamFor($this->phpLogText($application, self::PHP_LOG_DOWNLOAD_LINES))
            : $this->openWebserverLogStream($application, self::PHP_LOG_FILE);
    }

    /**
     * WordPress debug.log: the file lives at
     * `{install path}/wp-content/debug.log` relative to the project home.
     */
    public function wordpressLog(Application $application): string
    {
        // A missing debug.log is the normal state (Engine 404);
        // `FilesApi::readFile` reports and rethrows a real failure, which must
        // still reach the CA.
        try {
            // A stray byte in debug.log must not fail the JSON answer.
            return mb_scrub($this->api($application)->readFile($application->engineProject(), $this->wordpressDebugLogPath($application), self::PREVIEW_BYTES), 'UTF-8');
        } catch (EngineRequestException $e) {
            if ($e->engineStatus !== 404) {
                throw $e;
            }

            return '';
        }
    }

    /**
     * @param  callable(StreamInterface, Response): void  $sink
     */
    public function streamWordpressLog(Application $application, callable $sink): bool
    {
        try {
            $this->api($application)->streamFile($application->engineProject(), $this->wordpressDebugLogPath($application), $sink);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Null when the debug.log is absent (a normal state, an empty download); a
     * real failure still bubbles so the download answers 503 instead of an empty 200.
     */
    public function openWordpressLogStream(Application $application): ?StreamInterface
    {
        try {
            return $this->api($application)->openFileStream($application->engineProject(), $this->wordpressDebugLogPath($application));
        } catch (EngineRequestException $e) {
            if ($e->engineStatus !== 404) {
                throw $e;
            }

            return null;
        }
    }

    private function phpLogText(Application $application, int $lines): string
    {
        $found = $this->api($application)->phpErrorLog($application->engineProject(), $lines);

        return $found === [] ? '' : implode("\n", $found)."\n";
    }

    private function wordpressDebugLogPath(Application $application): string
    {
        $install = $this->documentRoot->wordpressInstallPath($application);
        if ($install !== null) {
            return $install.'/wp-content/debug.log';
        }

        $docroot = $this->documentRoot->documentRoot($application);

        return ($docroot === '' ? '' : $docroot.'/').'wp-content/debug.log';
    }

    private function isPlainText(string $filename): bool
    {
        return (bool) preg_match('/\.(log|txt)$/i', $filename);
    }

    private function assertFilename(string $filename): void
    {
        abort_unless((bool) preg_match('/^[A-Za-z0-9._-]+$/', $filename), 422, 'Invalid log filename.');
    }
}
