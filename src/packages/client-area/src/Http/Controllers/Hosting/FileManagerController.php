<?php

namespace PanelAlpha\ClientArea\Http\Controllers\Hosting;

use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Controller;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ApiKeys\Gate\ApiKeyGate;
use PanelAlpha\ClientArea\Hosting\FileManagerService;
use PanelAlpha\ClientArea\Http\EngineStream;
use PanelAlpha\ClientArea\Http\Requests\Hosting\FileManagerClipboardRequest;
use PanelAlpha\ClientArea\Http\Requests\Hosting\FileManagerItemsRequest;
use PanelAlpha\ClientArea\Http\Requests\Hosting\FileManagerPathRequest;
use PanelAlpha\ClientArea\Http\Requests\Hosting\FileManagerRenameRequest;
use PanelAlpha\ClientArea\Http\Requests\Hosting\FileManagerRequest;
use PanelAlpha\ClientArea\Http\Requests\Hosting\FileManagerUnzipRequest;
use PanelAlpha\ClientArea\Http\Requests\Hosting\FileManagerUpdateFileRequest;
use PanelAlpha\ClientArea\Http\Requests\Hosting\FileManagerUploadRequest;
use PanelAlpha\ClientArea\Http\Requests\Hosting\FileManagerZipRequest;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\ClientAreaRouteCall;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * File manager for the `fm` SPA under
 * `/api/file-manager/*`. `{application}` is the project id (ownership already
 * checked); the SPA sends `disk`/`path` query parameters. Payloads and
 * responses match the fm SPA 1:1, which reads a refusal as a 200 with
 * `result.status: "error"`; a REST key's call gets the same body with 422,
 * as the API answers every refusal ({@see answer()}).
 */
final class FileManagerController extends Controller
{
    private const string RANGE_NOT_SATISFIABLE = 'The requested range starts past the end of the file.';

    public function __construct(private readonly FileManagerService $files) {}

    public function initialize(Application $application): JsonResponse
    {
        return response()->json($this->files->initialize($application));
    }

    public function content(FileManagerPathRequest $request, Application $application): JsonResponse
    {
        return $this->answer($request, $this->files->content($application, $this->path($request)));
    }

    public function upload(FileManagerUploadRequest $request, Application $application): JsonResponse
    {
        $names = (array) $request->input('names', []);
        $files = self::uploadedFiles($request);

        // A multipart filename is cut at its last backslash, so only names[] can be trusted.
        $named = [];
        foreach ($files as $key => $file) {
            $named[$key] = Payload::string($names[$key] ?? '');
        }
        if (in_array('', $named, true)) {
            throw ValidationException::withMessages(['names' => ['The name of every uploaded file is required.']]);
        }
        if (array_diff_key($names, $files) !== []) {
            throw ValidationException::withMessages(self::missingFileRefusal(count($names)));
        }

        $uploads = [];
        foreach ($files as $key => $file) {
            $stream = fopen($file->getRealPath(), 'rb');
            if ($stream === false) {
                continue;
            }

            $uploads[] = ['stream' => $stream, 'name' => $named[$key]];
        }

        try {
            return $this->answer($request, $this->files->upload(
                $application,
                $this->path($request),
                $uploads,
                $request->boolean('overwrite'),
            ));
        } finally {
            foreach ($uploads as $upload) {
                if (is_resource($upload['stream'])) {
                    fclose($upload['stream']);
                }
            }
        }
    }

    public function createDirectory(FileManagerRequest $request, Application $application): JsonResponse
    {
        $params = $request->validated();

        return $this->answer($request, $this->files->createDirectory(
            $application,
            Payload::string($params['path'] ?? ''),
            Payload::string($params['name'] ?? ''),
        ));
    }

    public function createFile(FileManagerRequest $request, Application $application): JsonResponse
    {
        $params = $request->validated();

        return $this->answer($request, $this->files->createFile(
            $application,
            Payload::string($params['path'] ?? ''),
            Payload::string($params['name'] ?? ''),
        ));
    }

    public function updateFile(FileManagerUpdateFileRequest $request, Application $application): JsonResponse
    {
        $file = $request->file('file');
        if (! $file instanceof UploadedFile) {
            throw ValidationException::withMessages(['file' => ['The file field is required.']]);
        }

        $stream = fopen($file->getRealPath(), 'rb');
        if ($stream === false) {
            throw ValidationException::withMessages(['file' => ['The file could not be read.']]);
        }

        return $this->answer($request, $this->files->updateFile(
            $application,
            Payload::string($request->input('path', '')),
            $stream,
            Payload::string($request->input('name', '')),
            (int) $file->getSize(),
            // The editor saves a file it opened, so a deleted one is not written back. The MCP
            // tool `file_write` writes a file and makes it when it is not there (FileWriteTool).
            mustExist: $request->attributes->get(ClientAreaRouteCall::ATTRIBUTE) !== true,
            loadedMtime: Payload::int($request->input('mtime')),
        ), FileManagerService::TEXT_FILE_CHANGED);
    }

    public function delete(FileManagerItemsRequest $request, Application $application): JsonResponse
    {
        /** @var list<array<string, mixed>> $items */
        $items = $request->validated()['items'];

        // The browser deletes what its listing shows; an MCP tool call names the
        // paths itself and is told which of them were not there (file_delete).
        return $this->answer($request, $this->files->delete(
            $application,
            $items,
            reportMissing: $request->attributes->get(ClientAreaRouteCall::ATTRIBUTE) === true,
        ));
    }

    public function rename(FileManagerRenameRequest $request, Application $application): JsonResponse
    {
        $params = $request->validated();

        return $this->answer($request, $this->files->rename(
            $application,
            Payload::string($params['oldName'] ?? ''),
            Payload::string($params['newName'] ?? ''),
        ));
    }

    public function paste(FileManagerClipboardRequest $request, Application $application): JsonResponse
    {
        $params = $request->validated();

        return $this->answer($request, $this->files->paste(
            $application,
            Payload::string($params['path'] ?? ''),
            Payload::object($params['clipboard'] ?? null),
        ));
    }

    public function zip(FileManagerZipRequest $request, Application $application): JsonResponse
    {
        $params = $request->validated();

        return $this->answer($request, $this->files->zip(
            $application,
            Payload::string($params['path'] ?? ''),
            Payload::string($params['name'] ?? ''),
            Payload::object($params['elements'] ?? null),
        ));
    }

    public function unzip(FileManagerUnzipRequest $request, Application $application): JsonResponse
    {
        $params = $request->validated();

        return $this->answer($request, $this->files->unzip(
            $application,
            Payload::string($params['path'] ?? ''),
            Payload::nullableString($params['folder'] ?? null),
        ));
    }

    /**
     * GET /file-manager/download/{id} – streamed; the fm SPA opens it as a link
     * with `?disk=&path=`. `Content-Disposition` marks it a download.
     */
    public function download(FileManagerPathRequest $request, Application $application): StreamedResponse
    {
        return $this->stream($request, $application, $this->path($request), true);
    }

    /**
     * GET /file-manager/stream-file/{id} – the Audio/VideoPlayerModal source.
     * Forwards a Range header so the player can seek; a
     * media stream is never marked as an attachment.
     */
    public function streamFile(FileManagerPathRequest $request, Application $application): StreamedResponse
    {
        return $this->stream($request, $application, $this->path($request), false);
    }

    /**
     * GET /file-manager/preview/{id} – the image PreviewModal source:
     * `{image: 'data:<mime>;base64,…'}` (CA `PreviewModal.vue:133-134`).
     */
    public function preview(FileManagerPathRequest $request, Application $application): JsonResponse
    {
        return $this->answer($request, $this->files->preview($application, $this->path($request)));
    }

    /**
     * GET /file-manager/thumbnails/{id} – the Thumbnail.vue source.
     */
    public function thumbnails(FileManagerPathRequest $request, Application $application): JsonResponse
    {
        return $this->answer($request, $this->files->thumbnails($application, $this->path($request)));
    }

    private function stream(Request $request, Application $application, string $path, bool $download): StreamedResponse
    {
        $path = $this->files->normalizePath($path);
        $range = $request->header('Range');

        // Open the Engine stream first, so a failed read keeps its status
        // instead of opening as an empty file; copy the status (206) and range
        // headers.
        $response = $this->openDownload($application, $path, is_string($range) ? $range : null);
        $headers = EngineStream::headers($response);

        if ($download) {
            // HeaderUtils, as Laravel's `streamDownload`: non-ASCII filenames
            // get an encoded `filename*` and an ASCII fallback.
            $filename = basename($path);
            $headers['Content-Disposition'] = HeaderUtils::makeDisposition(
                HeaderUtils::DISPOSITION_ATTACHMENT,
                $filename,
                (string) preg_replace('/[^\x20-\x7e]|%/', '_', $filename),
            );
        } elseif (! self::isMedia($headers['Content-Type'] ?? '')) {
            // Only audio and video play inline: any other file (an uploaded HTML
            // or SVG) would run its scripts on the panel's origin.
            $filename = basename($path);
            $headers['Content-Type'] = 'application/octet-stream';
            $headers['Content-Disposition'] = HeaderUtils::makeDisposition(
                HeaderUtils::DISPOSITION_ATTACHMENT,
                $filename,
                (string) preg_replace('/[^\x20-\x7e]|%/', '_', $filename),
            );
        }

        // A client's file is never a document of the panel: no scripts, no
        // sniffing it into one.
        $headers['Content-Security-Policy'] = 'sandbox';
        $headers['X-Content-Type-Options'] = 'nosniff';

        return EngineStream::response($response, $headers);
    }

    /**
     * A Range past the end of the file is the caller's to correct: 416 with
     * the file's size, as a web server answers it, not an Engine failure.
     */
    private function openDownload(Application $application, string $path, ?string $range): ClientResponse
    {
        try {
            return $this->files->openDownload($application, $path, $range);
        } catch (EngineRequestException $e) {
            if ($e->engineStatus !== Response::HTTP_REQUESTED_RANGE_NOT_SATISFIABLE) {
                throw $e;
            }
            $contentRange = $e->response?->header('Content-Range') ?? '';

            abort(Response::HTTP_REQUESTED_RANGE_NOT_SATISFIABLE, self::RANGE_NOT_SATISFIABLE, $contentRange === '' ? [] : ['Content-Range' => $contentRange]);
        }
    }

    /** An audio or video type, the only ones the media players stream inline. */
    private static function isMedia(string $contentType): bool
    {
        return preg_match('~^\s*(audio|video)/[a-z0-9.+-]+\s*(;|$)~i', $contentType) === 1;
    }

    /**
     * The file manager's answer: a 200 for the fm SPA whatever its
     * `result.status`, a 422 for a REST key's call it refused. `$conflict`
     * is the refusal that is a 409 for every caller: a save refused because
     * the file changed in the meantime is a conflict, not a handled fm error.
     *
     * @param  array<string, mixed>  $result
     */
    private function answer(Request $request, array $result, ?string $conflict = null): JsonResponse
    {
        $outcome = Payload::object($result['result'] ?? null);
        $message = Payload::nullableString($outcome['message'] ?? null);
        if ($conflict !== null && $message === $conflict) {
            return response()->json(['message' => $message, ...$result], 409);
        }
        $refused = in_array(Payload::nullableString($outcome['status'] ?? null), ['error', 'danger'], true)
            && ApiKeyGate::callOf($request) !== null;
        if (! $refused) {
            return response()->json($result);
        }

        return response()->json(['message' => $message ?? 'The file manager refused the call.', ...$result], 422);
    }

    private function path(Request $request): string
    {
        return Payload::string($request->query('path', $request->input('path', '')));
    }

    /**
     * The uploaded `files[]` entries by their index, ignoring malformed entries.
     *
     * @return array<int|string, UploadedFile>
     */
    private static function uploadedFiles(Request $request): array
    {
        $bag = (array) $request->file('files', []);

        $files = [];
        foreach (array_keys($bag) as $key) {
            $file = self::asUploadedFile($bag[$key] ?? null);
            if ($file !== null) {
                $files[$key] = $file;
            }
        }

        return $files;
    }

    /**
     * A name came without its file: PHP dropped the files past `max_file_uploads`, or the client lost a part.
     *
     * @return array<string, list<string>>
     */
    private static function missingFileRefusal(int $names): array
    {
        $limit = (int) ini_get('max_file_uploads');

        return $names > $limit
            ? ['files' => [sprintf('At most %d files can be uploaded at once and you sent %d, so nothing was uploaded. Upload them in smaller groups.', $limit, $names)]]
            : ['names' => ['Every name needs its uploaded file.']];
    }

    private static function asUploadedFile(mixed $value): ?UploadedFile
    {
        return $value instanceof UploadedFile ? $value : null;
    }
}
