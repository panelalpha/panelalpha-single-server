<?php

namespace PanelAlpha\ClientArea\Hosting;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\Response;
use Illuminate\Validation\ValidationException;
use PanelAlpha\EngineClient\Api\FilesApi;
use PanelAlpha\EngineClient\EngineWriteGuard;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;
use Throwable;

/**
 * The file manager, backing the `fm` SPA under `/api/file-manager/*`. Every
 * Engine path lives in FilesApi; this service shapes the SPA's
 * `{result:{status,message}, directories, files}` envelope from the payloads
 * the SPA sends.
 */
final class FileManagerService
{
    // The old panel's error texts, which the fm SPA shows verbatim.
    private const TEXT_DIRECTORY_CONTENT = 'Unable to get content of directory.';

    private const TEXT_DELETE_FILE = 'Cannot delete selected file(s).';

    /** `%d` of `%d` items gone, the last of them `%s`, and the first one left `%s`. */
    private const string TEXT_DELETE_TIME_UP = 'The time for one request ran out: only the first %d of %d items were deleted, up to %s. Still there: %s and the items after it. Delete them again to remove the rest.';

    /** As above; `%s` is the item the delete failed on. */
    private const string TEXT_DELETE_STOPPED = 'Only the first %d of %d items were deleted, up to %s. Deleting %s failed, and the items after it were not tried.';

    /** The Engine refuses renaming a document root but not deleting it, which takes the site down. */
    private const TEXT_DELETE_SERVED = '%s holds the files a domain of this project serves, so it was not deleted. Delete the files inside it instead.';

    /** A rename or a cut takes a document root away from its domain as surely as a delete does. */
    private const TEXT_RENAME_SERVED = '%s holds the files a domain of this project serves, so it was not renamed. Rename the files inside it instead.';

    private const TEXT_MOVE_SERVED = '%s holds the files a domain of this project serves, so nothing was moved. Move the files inside it instead.';

    private const TEXT_COPY_FILE = 'Cannot copy selected file(s).';

    private const TEXT_MOVE_FILE = 'Cannot move selected file(s).';

    private const TEXT_PASTE_EXISTS = 'A file or folder with the same name is already in this folder, so nothing was pasted. Rename or delete it first.';

    private const string TEXT_PASTE_TOO_MANY = 'The time for one request ran out before anything was pasted. Choose fewer items, or the folder that holds them.';

    /** `%d` of `%d` items `%s` (copied or moved), the last of them `%s`, and the first one left `%s`. */
    private const string TEXT_PASTE_TIME_UP = 'The time for one request ran out: only the first %d of %d items were %s, up to %s. Not pasted: %s and the items after it. Select those again to paste the rest.';

    private const TEXT_PASTE_INTO_ITSELF = 'A folder cannot be pasted into itself or into a folder inside it, so nothing was pasted. Choose a folder outside it.';

    private const TEXT_CREATE_DIRECTORY = 'Cannot create directory.';

    private const TEXT_CREATE_FILE = 'Cannot create file.';

    /** `%s` is the folder a delete removed while the file was being made in it. */
    private const string TEXT_FOLDER_REMOVED = '%s was deleted while the file was being made, so no file was made.';

    /** A delete or a create that waited too long for another one on the project's files. */
    private const string TEXT_FILES_BUSY = 'Another change to these files is still running, so nothing was changed. Try again in a moment.';

    private const TEXT_NOT_WRITABLE = 'This folder is read-only for the project: choose a folder inside the project.';

    private const TEXT_UPDATE_FILE = 'Cannot update file.';

    private const TEXT_GENERATE_THUMBNAIL = 'Unable to generate thumbnail.';

    private const TEXT_GENERATE_PREVIEW = 'Unable to generate preview.';

    /** The Engine answers the same 404 for these three; `files/stat` tells them apart. */
    public const string TEXT_NO_SUCH_FILE = 'There is no file at %s.';

    public const string TEXT_IS_DIRECTORY = '%s is a folder, not a file: list it with the file list instead.';

    public const string TEXT_NOT_READABLE = '%s cannot be read: it is not a regular file inside the project, or the project may not read it.';

    private const TEXT_RENAME_FILE = 'Cannot rename file.';

    private const TEXT_RENAME_EXISTS = 'Cannot rename file: a file or folder with that name already exists.';

    private const TEXT_CREATE_ZIP = 'Cannot create ZIP archive.';

    private const string TEXT_ZIP_TIME_UP = 'The time for one request ran out, so no archive was made. Choose fewer items, or zip the folder that holds them.';

    /** `%s` is the archive's name. */
    private const TEXT_ZIP_EXISTS = 'A file or folder named %s is already in this folder, so no archive was made. Choose another name or delete it first.';

    /** `%d` is the archive name's length in bytes, `.zip` included. */
    private const TEXT_ZIP_NAME_TOO_LONG = 'The archive name is %d bytes long with .zip added; it may be at most 255 bytes. Choose a shorter name.';

    private const TEXT_EXTRACT_ZIP = 'Cannot extract ZIP archive.';

    private const TEXT_FILE_MOVED = 'Moved!';

    /** `%s` is the names of the files not uploaded. */
    private const TEXT_UPLOAD_QUOTA_FULL = "Not uploaded: %s. The project's disk quota is full: delete files you no longer need, then upload again.";

    /** `%s` is the names of the files not uploaded. */
    private const TEXT_UPLOAD_DISK_FULL = "Not uploaded: %s. The server's disk is full: try again later or contact your hosting provider.";

    /** `%s` is the names of the files not uploaded. */
    private const TEXT_UPLOAD_EXISTS = 'Not uploaded: %s. A file or folder with that name is already in this folder: upload it again and choose Overwrite, or rename it first.';

    /** `%s` is the names of the files not uploaded. */
    private const string TEXT_UPLOAD_BUSY = 'Not uploaded: %s. Another change to a file of that name is still running: try again in a moment.';

    /** `%s` is the folder's name; another request creating the same name is answered the same way. */
    private const TEXT_DIRECTORY_EXISTS = 'A file or folder named %s is already in this folder, so no folder was made. Choose another name or delete it first.';

    /** `%s` is the file's name; another request creating the same name is answered the same way. */
    private const TEXT_FILE_EXISTS = 'A file or folder named %s is already in this folder, so no file was made. Choose another name or delete it first.';

    /**
     * The kernel answers "Disk quota exceeded" both for the space and for the number of files (inodes) the project may
     * have, and does not say which, so the text names both.
     */
    private const TEXT_QUOTA_FULL = 'The project has used up its disk quota or its file limit (inodes), so nothing was written. Delete files or folders you no longer need, then try again.';

    private const TEXT_DISK_FULL = "The server's disk is full, so nothing was written. Try again later or contact your hosting provider.";

    /** The editor's save finds the file changed since the folder listing it was opened from. */
    public const string TEXT_FILE_CHANGED = 'This file was changed after you opened it (for example in another tab), so your version was not saved. Copy your changes, reload the folder and open the file again.';

    /** The kernel's words, and the Engine's when its own copy of an upload did not fit. */
    private const string ENGINE_DISK_FULL = '/No space left on device|Cannot stage the file contents/i';

    /** The Engine's problem code of a write the project's disk or inode quota stopped. */
    private const string ENGINE_QUOTA_EXCEEDED = 'disk_quota_exceeded';

    /** The longest file name a folder holds, in bytes. */
    private const MAX_NAME_BYTES = 255;

    /** The longest name the Engine's upload takes: it stages the file under the name and a 22-byte suffix. */
    private const ENGINE_UPLOAD_NAME_BYTES = 233;

    /** U+FFFD: what the Engine's listing shows in place of a name's bytes that are not UTF-8. */
    private const REPLACEMENT_CHARACTER = "\u{FFFD}";

    // The fm grid shows an 88x88 cover thumbnail; the preview box is capped at
    // the Engine's 1024 px maximum.
    private const THUMBNAIL_WIDTH = 88;

    private const THUMBNAIL_HEIGHT = 88;

    private const PREVIEW_BOX = 1024;

    /**
     * A non-image preview is read whole into one JSON body; the file manager
     * previews only images and `file_contents` answers at most 192 KiB, so a
     * larger read only costs the panel memory. Past this size the read stops.
     */
    private const PREVIEW_MAX_BYTES = 256 * 1024;

    /**
     * How long a bulk delete, paste or zip keeps calling the Engine, one item at a time. nginx answers 504 after 60 s while
     * PHP would go on deleting or zipping, so the loop stops before that and answers its error.
     */
    private const BULK_SECONDS = 45;

    private const TEXT_PREVIEW_TOO_LARGE = 'The file is too large to open here (more than 256 KB). Download it instead.';

    public function __construct(
        private readonly FileTreeGuard $tree,
        private readonly ServedFolders $served,
        private readonly FileNameLock $names,
    ) {}

    /**
     * Configuration the fm SPA reads on boot (upload limit in bytes, locale).
     *
     * @return array<string, mixed>
     */
    public function initialize(Application $application): array
    {
        return $this->success(null, [
            'config' => [
                'uploadMaxFilesize' => $this->uploadMaxFilesize(),
                'lang' => app()->getLocale() ?: 'en',
                'unsupportedActions' => [],
            ],
        ]);
    }

    /**
     * List one directory. `$path` is home-relative, `''` = the home root.
     *
     * @return array<string, mixed>
     */
    public function content(Application $application, string $path): array
    {
        $path = $this->normalizePath($path);

        // A non-2xx Engine answer becomes the fm SPA's `danger` envelope, never
        // a raw 502 that carries the Engine path.
        try {
            $listing = $this->files($application)->listing($application->engineProject(), $this->enginePath($path));
        } catch (EngineRequestException|EngineValidationException $e) {
            report($e);

            return $this->danger();
        }

        $directories = [];
        $files = [];
        foreach ($listing['entries'] as $entry) {
            $row = $this->entryRow($entry, $path);
            if ($row === null) {
                continue;
            }

            $row['type'] === 'dir' ? $directories[] = $row : $files[] = $row;
        }

        // The Engine lists at most 5000 entries; its `truncated`/`total` are passed on.
        return $this->success(null, [
            'directories' => $directories,
            'files' => $files,
            'truncated' => $listing['truncated'],
            'total' => $listing['total'],
        ]);
    }

    /**
     * Upload one or more files into `path` (the CA sends `files[]`).
     *
     * @param  list<array{stream: resource|string, name: string}>  $uploads
     * @return array<string, mixed>
     */
    public function upload(Application $application, string $path, array $uploads, bool $overwrite = false): array
    {
        $dir = $this->normalizePath($path);
        $api = $this->files($application);
        // A name skipped because it exists (or is being written) is not
        // uploaded: the answer is a warning naming each such file and why,
        // never `uploaded` for a write that did not happen.
        $skipped = [];
        // Which upload is being written and how many were, so a full disk can name what it stopped.
        $current = 0;
        $written = 0;

        try {
            foreach ($uploads as $current => $upload) {
                $name = $this->assertFilename((string) $upload['name']);
                $full = $this->childPath($dir, $name);

                // The Engine always overwrites; honour the CA's `overwrite=0` by
                // pre-checking `files/exists` and skipping the file, as the old
                // panel did. The check and the write hold the name's lock so
                // parallel uploads of one new name cannot overwrite each other.
                // An overwrite waits its turn, so it never lands between a save's check and its write.
                $lock = $overwrite ? $this->names->on($application->id, $full) : $this->names->on($application->id, $full, self::UPLOAD_LOCK_SECONDS);
                if ($overwrite) {
                    $this->names->wait($lock);
                } elseif (! $lock->get()) {
                    $skipped[] = $name;

                    continue;
                }
                try {
                    if (! $overwrite && $this->exists($api, $application, $full)) {
                        $skipped[] = $name;

                        continue;
                    }

                    if (! $this->writeFile($api, $application, $dir, $name, $upload['stream'])) {
                        return ['result' => ['status' => 'warning', 'message' => 'notAllUploaded']];
                    }
                    $written++;
                } finally {
                    FileNameLock::release($lock);
                }
            }
        } catch (LockTimeoutException) {
            return self::notUploaded(self::TEXT_UPLOAD_BUSY, array_slice($uploads, $current), $written);
        } catch (EngineRequestException $e) {
            // As in the old panel, any failure becomes the fm warning, never a 502.
            if ($e->engineStatus !== 400) {
                throw $e;
            }

            return $this->diskFull($e, array_slice($uploads, $current), $written)
                ?? ['result' => ['status' => 'warning', 'message' => 'notAllUploaded']];
        } catch (EngineValidationException $e) {
            return $this->quotaFull($e, array_slice($uploads, $current), $written)
                ?? $this->error($this->notWritable($e) ?? throw $e);
        }

        // `skipped` lets the MCP tool word the refusal for its own `overwrite` argument.
        return $skipped === [] ? $this->success('uploaded') : [
            'result' => ['status' => 'warning', 'message' => sprintf(self::TEXT_UPLOAD_EXISTS, implode(', ', $skipped))],
            'skipped' => $skipped,
        ];
    }

    /**
     * A write the disk quota (or a full disk) stopped, answered as a 400 with the copy's own error ({@see notUploaded()}).
     *
     * @param  list<array{stream: resource|string, name: string}>  $notUploaded
     * @return array{result: array{status: string, message: string}}|null null when the failure is not a full disk
     */
    private function diskFull(EngineRequestException $e, array $notUploaded, int $written): ?array
    {
        $engineText = $e->engineMessage ?? $e->getMessage();
        $text = match (true) {
            preg_match('/Disk quota exceeded/i', $engineText) === 1 => self::TEXT_UPLOAD_QUOTA_FULL,
            preg_match(self::ENGINE_DISK_FULL, $engineText) === 1 => self::TEXT_UPLOAD_DISK_FULL,
            default => null,
        };

        return $text === null ? null : self::notUploaded($text, $notUploaded, $written);
    }

    /**
     * A write the quota stopped, refused as the field error `disk_quota_exceeded`, as Engines from 2.5.3 answer it.
     *
     * @param  list<array{stream: resource|string, name: string}>  $notUploaded
     * @return array{result: array{status: string, message: string}}|null null when the refusal is not the quota's
     */
    private function quotaFull(EngineValidationException $e, array $notUploaded, int $written): ?array
    {
        $quota = array_filter($e->problems, static fn (array $problem): bool => ($problem['code'] ?? null) === self::ENGINE_QUOTA_EXCEEDED);

        return $quota === [] ? null : self::notUploaded(self::TEXT_UPLOAD_QUOTA_FULL, $notUploaded, $written);
    }

    /**
     * Names the file the write stopped at and those after it: an error when nothing was written, a warning when earlier
     * files were, so the browser still shows those.
     *
     * @param  list<array{stream: resource|string, name: string}>  $notUploaded
     * @return array{result: array{status: string, message: string}}
     */
    private static function notUploaded(string $text, array $notUploaded, int $written): array
    {
        $names = implode(', ', array_map(static fn (array $upload): string => (string) $upload['name'], $notUploaded));

        return ['result' => ['status' => $written === 0 ? 'error' : 'warning', 'message' => sprintf($text, $names)]];
    }

    /**
     * Open the Engine's download stream for a home-relative path, forwarding a
     * Range. The response is returned unread so the caller can copy its status
     * and Content-* headers.
     */
    public function openDownload(Application $application, string $path, ?string $range = null): Response
    {
        return $this->files($application)->downloadStream(
            $application->engineProject(),
            $this->enginePath($path),
            $range,
        );
    }

    private function exists(FilesApi $api, Application $application, string $path): bool
    {
        // A failed existence check is never "absent": the caller answers its
        // error instead of writing over an unknown file.
        return (bool) $api->exists($application->engineProject(), $this->enginePath($path))['exists'];
    }

    /** Whether the file's modification time (Engine `files/stat`, whole seconds) is no longer the given one. */
    private function modifiedSince(Application $application, string $path, int $mtime): bool
    {
        $current = Payload::int($this->files($application)->stat($application->engineProject(), $this->enginePath($path))['mtime'] ?? null);

        return $current !== null && $current !== $mtime;
    }

    /** How long an upload's name lock outlives a request that died holding it. */
    private const UPLOAD_LOCK_SECONDS = 900;

    /**
     * @return array<string, mixed>
     */
    public function createDirectory(Application $application, string $path, string $name): array
    {
        $dir = $this->normalizePath($path);
        $name = $this->assertFilename($name);
        $full = $this->childPath($dir, $name);
        $api = $this->files($application);

        // The Engine's mkdir makes parents and succeeds on an existing folder, so
        // a name that exists, or one another request is creating, is refused
        // like an existing file, under the same name lock.
        $lock = $this->names->on($application->id, $full);
        if (! $lock->get()) {
            return $this->error(sprintf(self::TEXT_DIRECTORY_EXISTS, $name));
        }
        try {
            if ($this->exists($api, $application, $full)) {
                return $this->error(sprintf(self::TEXT_DIRECTORY_EXISTS, $name));
            }
            $api->mkdir($application->engineProject(), $this->enginePath($full));
        } catch (EngineRequestException $e) {
            return $this->errorOnBadRequest($e, self::TEXT_CREATE_DIRECTORY);
        } catch (EngineValidationException $e) {
            return $this->error($this->notWritable($e) ?? throw $e);
        } finally {
            FileNameLock::release($lock);
        }

        $row = $this->directoryRow($full, $name, $dir);

        return $this->success('dirCreated', ['directory' => $row, 'tree' => [$row]]);
    }

    /**
     * Create an empty file.
     *
     * @return array<string, mixed>
     */
    public function createFile(Application $application, string $path, string $name): array
    {
        $startedAt = microtime(true);
        $dir = $this->normalizePath($path);
        $name = $this->assertFilename($name);
        $full = $this->childPath($dir, $name);
        $api = $this->files($application);

        // Never truncate an existing file; a failed existence check answers the
        // same error. The check and the write hold the name lock.
        $lock = $this->names->on($application->id, $full);
        if (! $lock->get()) {
            return $this->error(sprintf(self::TEXT_FILE_EXISTS, $name));
        }
        try {
            $refusal = $this->fileExistsRefusal($api, $application, $full, $name)
                ?? $this->inTurn($application, fn (): ?array => $this->folderRemovedRefusal($application, $dir, $startedAt)
                    ?? $this->writeEmptyFile($api, $application, $dir, $name));
        } finally {
            FileNameLock::release($lock);
        }

        return $refusal ?? $this->success('fileCreated', ['file' => $this->fileRow($full, $name, $dir, 0)]);
    }

    /**
     * The refusal of a new file whose name is taken, or whose check failed; null when the name is free.
     *
     * @return array{result: array{status: string, message: string}}|null
     */
    private function fileExistsRefusal(FilesApi $api, Application $application, string $full, string $name): ?array
    {
        try {
            return $this->exists($api, $application, $full) ? $this->error(sprintf(self::TEXT_FILE_EXISTS, $name)) : null;
        } catch (EngineRequestException $e) {
            return $this->errorOnBadRequest($e, self::TEXT_CREATE_FILE);
        }
    }

    /**
     * The refusal of a write into a folder a delete removed after the create
     * began: the Engine's write would make the folder again.
     *
     * @return array{result: array{status: string, message: string}}|null
     */
    private function folderRemovedRefusal(Application $application, string $dir, float $startedAt): ?array
    {
        $removed = $this->tree->removedSince($application->id, $dir, $startedAt);

        return $removed === null ? null : $this->error(sprintf(self::TEXT_FOLDER_REMOVED, $removed));
    }

    /**
     * Writes an empty file as an upload: the Engine's `files/put-contents` refuses empty contents.
     *
     * @return array{result: array{status: string, message: string}}|null the refusal, null once written
     */
    private function writeEmptyFile(FilesApi $api, Application $application, string $dir, string $name): ?array
    {
        $empty = fopen('php://temp', 'rb+');
        if ($empty === false) {
            return $this->error(self::TEXT_CREATE_FILE);
        }

        try {
            return $this->writeFile($api, $application, $dir, $name, $empty) ? null : $this->error(self::TEXT_CREATE_FILE);
        } catch (EngineRequestException $e) {
            return $this->errorOnBadRequest($e, self::TEXT_CREATE_FILE);
        } catch (EngineValidationException $e) {
            return $this->error($this->notWritable($e) ?? throw $e);
        } finally {
            if (is_resource($empty)) {
                fclose($empty);
            }
        }
    }

    /**
     * Overwrite a file: the CA posts multipart `file` + `path` (the directory).
     *
     * @param  resource|string  $stream
     * @return array<string, mixed>
     */
    public function updateFile(Application $application, string $path, $stream, string $filename, int $size = 0, bool $mustExist = false, ?int $loadedMtime = null): array
    {
        $dir = $this->normalizePath($path);
        $name = $this->assertFilename($filename);
        $full = $this->childPath($dir, $name);

        try {
            $refusal = $this->names->inTurn($application->id, $full, fn (): ?array => $this->inTurn(
                $application,
                fn (): ?array => $this->saveRefusal($application, $full, $mustExist, $loadedMtime)
                    ?? $this->save($application, $dir, $name, $stream, $loadedMtime),
            ));
        } catch (LockTimeoutException) {
            return $this->error(self::TEXT_FILES_BUSY);
        } catch (EngineRequestException $e) {
            return $this->errorOnBadRequest($e, self::TEXT_UPDATE_FILE);
        }

        return $refusal ?? $this->success('fileUpdated', ['file' => $this->fileRow($full, $name, $dir, $size)]);
    }

    /**
     * The refusal of a save that would bring back a file deleted since it was opened, or lose a change made to it in
     * the meantime (another tab, an upload, the site itself); called in turn with every other write of the file.
     *
     * @return array{result: array{status: string, message: string}}|null
     */
    private function saveRefusal(Application $application, string $full, bool $mustExist, ?int $loadedMtime): ?array
    {
        if ($mustExist && ! $this->exists($this->files($application), $application, $full)) {
            return $this->error(self::TEXT_UPDATE_FILE);
        }

        return $loadedMtime !== null && $this->modifiedSince($application, $full, $loadedMtime)
            ? $this->error(self::TEXT_FILE_CHANGED)
            : null;
    }

    /**
     * @param  resource|string  $stream
     * @return array{result: array{status: string, message: string}}|null the refusal, null once written
     */
    private function save(Application $application, string $dir, string $name, $stream, ?int $loadedMtime): ?array
    {
        self::waitOutSecond($loadedMtime);

        return $this->writeFile($this->files($application), $application, $dir, $name, $stream) ? null : $this->error(self::TEXT_UPDATE_FILE);
    }

    /**
     * Modification times are whole seconds: a save in the very second its file was last changed would leave the time as
     * it was, and the next save of the same old version would pass for a current one.
     */
    private static function waitOutSecond(?int $mtime): void
    {
        while ($mtime === time()) {
            usleep(20_000);
        }
    }

    /**
     * Delete the CA's `items[]` (each `{path, type}`).
     *
     * @param  list<array<string, mixed>>  $items
     * @param  bool  $reportMissing  a path that is not there is the answer's error, naming it and what was deleted
     * @return array<string, mixed>
     */
    public function delete(Application $application, array $items, bool $reportMissing = false): array
    {
        $paths = $this->itemPaths($items);
        // Before any wait for another change: nginx counts that time too.
        $deadline = $this->bulkDeadline();

        return $this->deleteRefusal($application, $paths)
            ?? $this->inTurn($application, fn (): array => $this->removeEach($application, $paths, $reportMissing, $deadline));
    }

    /**
     * Runs a change that a delete and a create may not run alongside ({@see FileTreeGuard}).
     *
     * @template T of array<string, mixed>|null
     *
     * @param  callable(): T  $change
     * @return T|array{result: array{status: string, message: string}}
     */
    private function inTurn(Application $application, callable $change): ?array
    {
        try {
            return $this->tree->inTurn($application->id, $change);
        } catch (LockTimeoutException) {
            return $this->error(self::TEXT_FILES_BUSY);
        }
    }

    /**
     * Every item's path, normalized.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<string>
     */
    private function itemPaths(array $items): array
    {
        return array_map(fn (mixed $item): string => $this->normalizePath(Payload::string($item['path'] ?? '')), $items);
    }

    /**
     * The refusal of a delete that would take more than files: an empty path is the home itself, which the Engine
     * never removes, and a folder a domain serves takes the site down. Every path is guarded, whatever `type` the
     * caller gave it: the Engine remove is recursive. Null when nothing is refused.
     *
     * @param  list<string>  $paths
     * @return array<string, mixed>|null
     */
    private function deleteRefusal(Application $application, array $paths): ?array
    {
        if (in_array('', $paths, true)) {
            return $this->error(self::TEXT_DELETE_FILE);
        }
        $served = $this->served->holding($application, $paths);

        return $served === null ? null : $this->error(sprintf(self::TEXT_DELETE_SERVED, $served));
    }

    /**
     * Removes each path. The browser deletes what its listing shows, so a path gone since is deleted already; an API
     * client names the paths itself and is told which were not there (`$reportMissing`).
     *
     * @param  list<string>  $paths
     * @return array<string, mixed>
     */
    private function removeEach(Application $application, array $paths, bool $reportMissing, float $deadline): array
    {
        $api = $this->files($application);
        $deleted = [];
        $missing = [];

        foreach ($paths as $index => $path) {
            if ($index > 0 && $this->pastDeadline($deadline)) {
                return $this->partlyDeleted(self::TEXT_DELETE_TIME_UP, $paths, $index, $deleted, $reportMissing ? $missing : []);
            }

            try {
                $api->remove($application->engineProject(), $this->enginePath($path));
                $deleted[] = $path;
                $this->tree->recordRemoved($application->id, $path);
            } catch (EngineException|EngineValidationException $e) {
                if (! self::isMissingPath($e) || str_contains($path, self::REPLACEMENT_CHARACTER)) {
                    return $this->deleteFailure($e, $paths, $index, $deleted, $reportMissing ? $missing : []);
                }
                $missing[] = $path;
            }
        }

        return $reportMissing && $missing !== [] ? $this->error(self::missingSentence($missing, $deleted)) : $this->success('deleted');
    }

    /**
     * One Engine call per item with no undo, so a delete that stopped after some were gone says which.
     *
     * @param  list<string>  $paths
     * @param  int  $index  the item it failed on
     * @param  list<string>  $deleted
     * @param  list<string>  $missing
     * @return array<string, mixed>
     *
     * @throws EngineException|EngineValidationException when nothing was deleted yet
     */
    private function deleteFailure(EngineException|EngineValidationException $e, array $paths, int $index, array $deleted, array $missing): array
    {
        if ($deleted !== []) {
            report($e);

            return $this->partlyDeleted(self::TEXT_DELETE_STOPPED, $paths, $index, $deleted, $missing);
        }
        if (self::isMissingPath($e)) {
            return $this->error(self::TEXT_DELETE_FILE);
        }

        return $e instanceof EngineRequestException ? $this->errorOnBadRequest($e, self::TEXT_DELETE_FILE) : throw $e;
    }

    /**
     * The items go in the order they were sent, so a count and the two paths at the cut name every one of them.
     *
     * @param  list<string>  $paths
     * @param  int  $index  the first item not deleted, never the first of all
     * @param  list<string>  $deleted
     * @param  list<string>  $missing  the paths the caller is told were not there
     * @return array<string, mixed>
     */
    private function partlyDeleted(string $text, array $paths, int $index, array $deleted, array $missing): array
    {
        $sentence = sprintf($text, $index, count($paths), $paths[$index - 1], $paths[$index])
            .($missing === [] ? '' : ' Not found among those: '.implode(', ', $missing).'.');

        return [...$this->error($sentence), 'deleted' => $deleted];
    }

    /**
     * The Engine's per-path 404 (`Invalid path`): the path no longer exists, so it is deleted already, as with the old
     * `rm -rf`. Not for a name listed with U+FFFD, a non-UTF-8 name whose file is still there.
     */
    private static function isMissingPath(EngineException|EngineValidationException $e): bool
    {
        return $e instanceof EngineRequestException && $e->engineStatus === 404 && $e->response?->json('message') === 'Invalid path';
    }

    /**
     * @param  list<string>  $missing
     * @param  list<string>  $deleted
     */
    private static function missingSentence(array $missing, array $deleted): string
    {
        return 'Not found, so not deleted: '.implode(', ', $missing).'. '
            .($deleted === [] ? 'Nothing was deleted.' : 'Deleted: '.implode(', ', $deleted).'.');
    }

    /**
     * Rename by moving `oldName` to `newName` (both are full home-relative
     * paths; dots are not trimmed).
     *
     * @return array<string, mixed>
     */
    public function rename(Application $application, string $oldName, string $newName): array
    {
        $source = $this->normalizePath($oldName);
        $destination = $this->normalizePath($this->assertNewNameLength($newName));

        if ($source === '' || $destination === '') {
            throw ValidationException::withMessages(['path' => ['Invalid path.']]);
        }
        // The new name takes the create rule (at most 255 bytes, no NUL).
        try {
            $this->assertFilename(basename($destination));
        } catch (ValidationException) {
            throw ValidationException::withMessages(['newName' => ['Invalid file name.']]);
        }

        if ($destination !== $source) {
            $served = $this->served->holding($application, [$source]);
            if ($served !== null) {
                return $this->error(sprintf(self::TEXT_RENAME_SERVED, $served));
            }
        }

        // The Engine move replaces an existing destination; the fm SPA refuses
        // that name ("File exists"), so the API does too. A failed check
        // answers the same error. The check and the move hold a lock on the
        // destination, and a rename that finds it held is refused as an
        // existing name.
        $api = $this->files($application);
        $lock = $this->names->on($application->id, $destination);
        if (! $lock->get()) {
            return $this->error(self::TEXT_RENAME_EXISTS);
        }
        try {
            if ($destination !== $source && $this->exists($api, $application, $destination)) {
                return $this->error(self::TEXT_RENAME_EXISTS);
            }
            $api->move($application->engineProject(), $this->enginePath($source), $this->enginePath($destination));
        } catch (EngineRequestException $e) {
            return $this->errorOnBadRequest($e, self::TEXT_RENAME_FILE);
        } finally {
            FileNameLock::release($lock);
        }

        return $this->success('renamed');
    }

    /**
     * Paste the clipboard (`{type, directories[], files[]}`) into `path`. The
     * fm SPA has no `moved` key, so it shows the moved text verbatim.
     *
     * @param  array<string, mixed>  $clipboard
     * @return array<string, mixed>
     */
    public function paste(Application $application, string $path, array $clipboard): array
    {
        $type = self::clipboardType($clipboard);
        $destination = $this->normalizePath($path);
        $sources = $this->clipboardSources($clipboard);
        $deadline = $this->bulkDeadline();

        $refusal = $this->pasteRefusal($application, $type, $destination, $sources);
        if ($refusal !== null) {
            return $refusal;
        }

        $api = $this->files($application);
        $locks = [];
        $done = [];

        try {
            $refusal = $this->claimPasteTargets($api, $application, $type, $destination, $sources, $locks, $deadline);
            if ($refusal !== null) {
                return $refusal;
            }
            foreach ($sources as $source) {
                if ($done !== [] && $this->pastDeadline($deadline)) {
                    return $this->partlyPasted($type, $sources, $done);
                }
                $this->pasteOne($api, $application, $type, $source, $destination);
                $done[] = $source;
            }
        } catch (EngineRequestException|EngineValidationException $e) {
            return $this->pasteFailure($e, $type, $done);
        } finally {
            foreach ($locks as $lock) {
                FileNameLock::release($lock);
            }
        }

        return $this->success($type === 'cut' ? self::TEXT_FILE_MOVED : 'copied');
    }

    /**
     * @param  array<string, mixed>  $clipboard
     * @return 'copy'|'cut'
     *
     * @throws ValidationException
     */
    private static function clipboardType(array $clipboard): string
    {
        $type = Payload::string($clipboard['type'] ?? '');
        if ($type !== 'copy' && $type !== 'cut') {
            throw ValidationException::withMessages(['clipboard' => ['Invalid clipboard.']]);
        }

        return $type;
    }

    /**
     * The clipboard's folders and files, normalized, without the empty ones.
     *
     * @param  array<string, mixed>  $clipboard
     * @return list<string>
     */
    private function clipboardSources(array $clipboard): array
    {
        $sources = array_merge(
            Payload::strings($clipboard['directories'] ?? null),
            Payload::strings($clipboard['files'] ?? null),
        );

        return array_values(array_filter(array_map($this->normalizePath(...), $sources), static fn (string $source): bool => $source !== ''));
    }

    /**
     * Why the paste is refused before the Engine is asked anything, or null.
     * An empty clipboard pastes nothing. A folder pasted into itself or a
     * folder below it is refused: an Engine whose cp does not refuse it copies
     * a level or more before it fails, leaving a half-copied tree behind the
     * error. A folder can come in `files` too, so every source of a cut is
     * checked for a served folder.
     *
     * @param  list<string>  $sources
     * @return array<string, mixed>|null
     */
    private function pasteRefusal(Application $application, string $type, string $destination, array $sources): ?array
    {
        if ($sources === []) {
            return $this->error(self::pasteFailedText($type));
        }
        foreach ($sources as $source) {
            if (str_starts_with($destination.'/', $source.'/')) {
                return $this->error(self::TEXT_PASTE_INTO_ITSELF);
            }
        }
        if ($type === 'cut') {
            $served = $this->served->holding($application, $sources);
            if ($served !== null) {
                return $this->error(sprintf(self::TEXT_MOVE_SERVED, $served));
            }
        }

        return null;
    }

    /**
     * Locks and checks every target name, and the destination; the refusal,
     * or null. The Engine's cp/mv replace an entry of the same name in the
     * destination (and a cut then removes the source), so every name is
     * checked before anything is copied or moved and a refused paste changes
     * nothing. Each name is locked from its check until the paste is done; a
     * name another request is writing is refused as an existing one. While the
     * Engines are read-only the copy or move is refused before it is sent, so
     * nothing is checked first.
     *
     * The destination must be a folder: the Engine's cp/mv onto a file replace
     * it, and onto a missing path they create the copy under that name. The
     * home root is always a folder.
     *
     * @param  list<string>  $sources
     * @param  list<\Illuminate\Contracts\Cache\Lock>  $locks  the locks taken, for the caller to release
     * @return array<string, mixed>|null
     */
    private function claimPasteTargets(FilesApi $api, Application $application, string $type, string $destination, array $sources, array &$locks, float $deadline): ?array
    {
        $writable = ! app(EngineWriteGuard::class)->isReadOnly();
        foreach ($writable ? $sources : [] as $source) {
            if ($locks !== [] && $this->pastDeadline($deadline)) {
                return $this->error(self::TEXT_PASTE_TOO_MANY);
            }
            $target = $this->childPath($destination, self::baseName($source));
            $lock = $this->names->on($application->id, $target);
            if (! $lock->get()) {
                return $this->error(self::TEXT_PASTE_EXISTS);
            }
            $locks[] = $lock;
            if ($this->exists($api, $application, $target)) {
                return $this->error(self::TEXT_PASTE_EXISTS);
            }
        }
        if ($writable && $destination !== '' && ! $this->isDirectory($api, $application, $destination)) {
            return $this->error(self::pasteFailedText($type));
        }

        return null;
    }

    private static function baseName(string $path): string
    {
        $slash = strrpos($path, '/');

        return $slash === false ? $path : substr($path, $slash + 1);
    }

    /**
     * The Engine's cp/mv take the destination directory, never
     * `<dir>/<basename>`, which the Engine nests into an existing directory.
     */
    private function pasteOne(FilesApi $api, Application $application, string $type, string $source, string $destination): void
    {
        $type === 'cut'
            ? $api->move($application->engineProject(), $this->enginePath($source), $this->enginePath($destination))
            : $api->copy($application->engineProject(), $this->enginePath($source), $this->enginePath($destination));
    }

    /**
     * One Engine call per item with no undo, so after a partial failure the
     * answer names what was moved or copied.
     *
     * @param  list<string>  $done
     * @return array<string, mixed>
     *
     * @throws EngineValidationException when nothing was pasted yet
     */
    private function pasteFailure(EngineRequestException|EngineValidationException $e, string $type, array $done): array
    {
        if ($done !== []) {
            if ($e instanceof EngineRequestException && $e->engineStatus !== 400) {
                report($e);
            }

            return $this->error(($type === 'cut' ? self::TEXT_MOVE_FILE.' Moved before the error: ' : self::TEXT_COPY_FILE.' Copied before the error: ')
                .implode(', ', $done).'.');
        }
        if ($e instanceof EngineValidationException) {
            throw $e;
        }

        return $this->errorOnBadRequest($e, self::pasteFailedText($type));
    }

    /**
     * The items go in the order they were sent, as in {@see partlyDeleted()}.
     *
     * @param  list<string>  $sources
     * @param  non-empty-list<string>  $done
     * @return array<string, mixed>
     */
    private function partlyPasted(string $type, array $sources, array $done): array
    {
        $count = count($done);

        return [
            ...$this->error(sprintf(self::TEXT_PASTE_TIME_UP, $count, count($sources), $type === 'cut' ? 'moved' : 'copied', $done[$count - 1], $sources[$count] ?? '')),
            'pasted' => $done,
        ];
    }

    private static function pasteFailedText(string $type): string
    {
        return $type === 'cut' ? self::TEXT_MOVE_FILE : self::TEXT_COPY_FILE;
    }

    /**
     * Zip `path`/`name` from the CA's `elements{…}`. Calls
     * `files/zip` once per element with the same `zip_path`; the Engine appends.
     *
     * @param  array<string, mixed>  $elements
     * @return array<string, mixed>
     */
    public function zip(Application $application, string $path, string $name, array $elements): array
    {
        $dir = $this->normalizePath($path);
        $name = $this->assertFilename($name);
        // `zip` adds `.zip` to a name without an extension, so the existence
        // check and the clean-up of a failed zip use that name too.
        if (! str_contains($name, '.')) {
            $name .= '.zip';
        }
        if (strlen($name) > self::MAX_NAME_BYTES) {
            throw ValidationException::withMessages(['name' => [sprintf(self::TEXT_ZIP_NAME_TOO_LONG, strlen($name))]]);
        }
        $zipPath = $this->childPath($dir, $name);

        $targets = array_merge(
            Payload::strings($elements['directories'] ?? null),
            Payload::strings($elements['files'] ?? null),
        );

        if ($targets === []) {
            return $this->error(self::TEXT_CREATE_ZIP);
        }

        // One `files/zip` call per element with the same `zip_path`: the Engine
        // appends (`zip -r`).
        $lock = null;
        try {
            // The append would also add to an existing archive, so an existing
            // name is refused and locked from the check until the archive is
            // written. While the Engines are read-only the zip is refused before
            // it is sent, so nothing is checked first.
            if (! app(EngineWriteGuard::class)->isReadOnly()) {
                $lock = $this->names->on($application->id, $zipPath);
                if (! $lock->get()) {
                    $lock = null;

                    return $this->error(sprintf(self::TEXT_ZIP_EXISTS, $name));
                }
                if ($this->exists($this->files($application), $application, $zipPath)) {
                    return $this->error(sprintf(self::TEXT_ZIP_EXISTS, $name));
                }
            }
            $this->zipEach($application, $zipPath, $targets);
        } catch (EngineRequestException $e) {
            return $this->errorOnBadRequest($e, self::TEXT_CREATE_ZIP);
        } catch (EngineValidationException $e) {
            // The folder the archive goes into is read-only for the project (the
            // home itself on classic hosting): say so, as an upload there does.
            return $this->error($this->notWritable($e) ?? throw $e);
        } catch (\OverflowException) {
            // zipEach() stopped at its deadline and removed the archive it began.
            return $this->error(self::TEXT_ZIP_TIME_UP);
        } finally {
            if ($lock !== null) {
                FileNameLock::release($lock);
            }
        }

        return $this->success(null);
    }

    /**
     * One `files/zip` call per element with the same `zip_path`. When the
     * Engine refuses an element after an earlier one was added, the partial
     * archive is removed; {@see zip()} refuses an existing name, so the
     * archive is always this zip's own.
     *
     * @param  list<string>  $targets
     */
    private function zipEach(Application $application, string $zipPath, array $targets): void
    {
        $api = $this->files($application);
        $project = $application->engineProject();
        $written = false;
        $deadline = $this->bulkDeadline();

        try {
            foreach ($targets as $index => $target) {
                if ($index > 0 && $this->pastDeadline($deadline)) {
                    throw new \OverflowException('The selection took too long to add to the archive.');
                }
                $api->zip($project, $this->enginePath($zipPath), $this->enginePath($target));
                $written = true;
            }
        } catch (Throwable $e) {
            if ($written) {
                try {
                    $api->remove($project, $this->enginePath($zipPath), false);
                } catch (Throwable $cleanup) {
                    report($cleanup);
                }
            }

            throw $e;
        }
    }

    /** When a bulk delete, paste or zip stops calling the Engine; `client-area.file_manager_bulk_seconds` overrides it. */
    private function bulkDeadline(): float
    {
        $seconds = config('client-area.file_manager_bulk_seconds');

        return microtime(true) + (is_numeric($seconds) ? (float) $seconds : self::BULK_SECONDS);
    }

    private function pastDeadline(float $deadline): bool
    {
        return microtime(true) >= $deadline;
    }

    /**
     * Extract `path` into `folder` (under the archive's directory), or beside
     * it when `folder` is empty.
     *
     * @return array<string, mixed>
     */
    public function unzip(Application $application, string $path, ?string $folder): array
    {
        $zipPath = $this->normalizePath($path);
        if ($zipPath === '') {
            throw ValidationException::withMessages(['path' => ['Invalid path.']]);
        }

        $dir = str_contains($zipPath, '/') ? substr($zipPath, 0, (int) strrpos($zipPath, '/')) : '';
        $target = $dir;
        if (is_string($folder) && trim($folder) !== '') {
            $folder = $this->assertFilename($folder, 'folder');
            $target = $this->childPath($dir, $folder);
        }

        try {
            $this->files($application)->unzip($application->engineProject(), $this->enginePath($zipPath), $this->enginePath($target));
        } catch (EngineRequestException $e) {
            return $this->errorOnBadRequest($e, self::TEXT_EXTRACT_ZIP);
        }

        return $this->success(null);
    }

    /**
     * The image PreviewModal source: `{image: 'data:<mime>;base64,…'}`. An
     * image is resized by the Engine (`files/thumbnail`, `fit=contain` within
     * its 1024 px maximum) so a large photo is never streamed whole; a
     * non-image uses `files/download`. A failure answers the error envelope.
     *
     * @return array<string, mixed>
     */
    public function preview(Application $application, string $path): array
    {
        $path = $this->normalizePath($path);
        $image = $this->isImage($path);

        try {
            if ($image) {
                $bytes = $this->webpThumbnail($application, $path, self::PREVIEW_BOX, self::PREVIEW_BOX, 'contain');
                $mime = 'image/webp';
            } else {
                $bytes = $this->readAtMost($application, $path, self::PREVIEW_MAX_BYTES);
                $mime = $this->mime($path);
            }
        } catch (\Throwable $e) {
            return $this->error($this->previewRefusal($application, $path, $e));
        }

        if ($bytes === null) {
            return $this->error(self::TEXT_PREVIEW_TOO_LARGE);
        }

        // An empty thumbnail is a failure; an empty file is just empty (the
        // MCP `file_contents` reads it through here).
        if ($bytes === '' && $image) {
            return $this->error(self::TEXT_GENERATE_PREVIEW);
        }

        return ['image' => 'data:'.$mime.';base64,'.base64_encode($bytes)];
    }

    /**
     * Why a preview read failed. The Engine's `files/download` answers the same
     * 404 for a missing path, a folder and an unreadable path; `files/stat`
     * tells them apart, so the caller learns whether to create the file, list
     * the folder or give up. Any other failure keeps the generic text.
     */
    private function previewRefusal(Application $application, string $path, Throwable $e): string
    {
        if (! $e instanceof EngineRequestException || $e->engineStatus !== 404) {
            report($e);

            return self::TEXT_GENERATE_PREVIEW;
        }

        try {
            $entry = $this->files($application)->stat($application->engineProject(), $this->enginePath($path));
        } catch (EngineRequestException $statError) {
            return $statError->engineStatus === 404 ? sprintf(self::TEXT_NO_SUCH_FILE, $path) : self::TEXT_GENERATE_PREVIEW;
        } catch (Throwable $statError) {
            report($statError);

            return self::TEXT_GENERATE_PREVIEW;
        }

        $type = Payload::string($entry['type'] ?? '');
        if ($type === 'dir' || ($type === 'link' && Payload::string($entry['target_type'] ?? '') === 'dir')) {
            return sprintf(self::TEXT_IS_DIRECTORY, $path);
        }

        return sprintf(self::TEXT_NOT_READABLE, $path);
    }

    /**
     * A file's bytes, or null once it turns out longer than $maxBytes: the read
     * stops there instead of buffering the rest.
     */
    private function readAtMost(Application $application, string $path, int $maxBytes): ?string
    {
        $contents = '';
        $tooLarge = false;
        $this->files($application)->streamFile(
            $application->engineProject(),
            $this->enginePath($path),
            function ($body) use (&$contents, &$tooLarge, $maxBytes): void {
                while (! $body->eof()) {
                    $contents .= $body->read(65536);
                    if (strlen($contents) > $maxBytes) {
                        $tooLarge = true;

                        return;
                    }
                }
            },
        );

        return $tooLarge ? null : $contents;
    }

    /**
     * The Thumbnail.vue source: an 88x88 cover webp as a data URI (Engine
     * `files/thumbnail`). A 422 or 404 answers the error envelope.
     *
     * @return array<string, mixed>
     */
    public function thumbnails(Application $application, string $path): array
    {
        try {
            $bytes = $this->webpThumbnail($application, $path, self::THUMBNAIL_WIDTH, self::THUMBNAIL_HEIGHT, 'cover');
        } catch (EngineRequestException|EngineValidationException $e) {
            report($e);

            return $this->error(self::TEXT_GENERATE_THUMBNAIL);
        }

        if ($bytes === '') {
            return $this->error(self::TEXT_GENERATE_THUMBNAIL);
        }

        return $this->success(null, ['image' => 'data:image/webp;base64,'.base64_encode($bytes)]);
    }

    private function notWritable(EngineValidationException $e): ?string
    {
        foreach ($e->problems as $problem) {
            if (($problem['code'] ?? null) === 'not_writable') {
                $message = Payload::nullableString($problem['message'] ?? null);

                return $message !== null && $message !== '' ? $message : self::TEXT_NOT_WRITABLE;
            }
        }

        return null;
    }

    /**
     * The old panel's `{result:{status:'error',message:…}}` envelope the fm SPA
     * checks before anything else (`FileManager.vue:156-165`).
     *
     * @return array{result: array{status: string, message: string}}
     */
    private function error(string $message): array
    {
        return ['result' => ['status' => 'error', 'message' => $message]];
    }

    /**
     * @param  array<string, mixed>  $extra  the keys the fm SPA commits next to `result`
     * @return array<string, mixed>
     */
    private function success(?string $message, array $extra = []): array
    {
        return ['result' => ['status' => 'success', 'message' => $message], ...$extra];
    }

    /**
     * An Engine 400 is the fm SPA's error envelope; any other failure is not
     * the user's to fix and is rethrown. A write the quota or a full disk
     * stopped says so, since the operation's fixed text would not.
     *
     * @return array{result: array{status: string, message: string}}
     *
     * @throws EngineRequestException
     */
    private function errorOnBadRequest(EngineRequestException $e, string $message): array
    {
        if ($e->engineStatus !== 400) {
            throw $e;
        }

        $engineText = $e->engineMessage ?? $e->getMessage();

        return $this->error(match (true) {
            preg_match('/Disk quota exceeded/i', $engineText) === 1 => self::TEXT_QUOTA_FULL,
            preg_match(self::ENGINE_DISK_FULL, $engineText) === 1 => self::TEXT_DISK_FULL,
            default => $message,
        });
    }

    /**
     * The fm SPA's `danger` envelope: it selects the root directory and
     * reloads. A non-2xx Engine listing answer must not surface as a raw 502
     * carrying the Engine path.
     *
     * @return array{result: array{status: string, message: string}}
     */
    private function danger(string $message = self::TEXT_DIRECTORY_CONTENT): array
    {
        return ['result' => ['status' => 'danger', 'message' => $message]];
    }

    private function mime(string $path): string
    {
        return match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'svg' => 'image/svg+xml',
            'bmp' => 'image/bmp',
            default => 'application/octet-stream',
        };
    }

    /**
     * The fm SPA's image extensions, the formats `files/thumbnail` can encode.
     */
    private function isImage(string $path): bool
    {
        return in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['png', 'jpg', 'jpeg', 'gif', 'webp'], true);
    }

    /**
     * A filename's extension (no dot), or ''.
     */
    private function extension(string $name): string
    {
        $dot = strrpos($name, '.');

        return $dot === false ? '' : substr($name, $dot + 1);
    }

    /**
     * The Engine's webp bytes for one image (empty string when the Engine sent
     * an empty body). The caller turns an Engine error into its envelope.
     *
     * @throws EngineRequestException|EngineValidationException
     */
    private function webpThumbnail(Application $application, string $path, int $width, int $height, string $fit): string
    {
        return $this->files($application)->thumbnail(
            $application->engineProject(),
            $this->enginePath($this->normalizePath($path)),
            $width,
            $height,
            $fit,
        );
    }

    private function files(Application $application): FilesApi
    {
        return new FilesApi($application->engine());
    }

    /**
     * Reject a home-relative path that tries to leave the project home.
     * Kept public for the streamed download route.
     */
    public function assertSafePath(string $path): void
    {
        $this->normalizePath($path);
    }

    /**
     * The path as the Engine must receive it: the project home root (`''` from
     * the CA) is sent as `/`, because the Engine turns an empty string into
     * `null` and its `required` rule then answers 422.
     */
    private function enginePath(string $path): string
    {
        $path = $this->normalizePath($path);

        return $path === '' ? '/' : $path;
    }

    /**
     * A new name too long for a file name is refused as the name, before
     * {@see HomePath::normalize()} would refuse the whole path it makes too long.
     */
    private function assertNewNameLength(string $newName): string
    {
        if (strlen(basename($newName)) > self::MAX_NAME_BYTES) {
            throw ValidationException::withMessages(['newName' => ['Invalid file name.']]);
        }

        return $newName;
    }

    /** Every path field goes through {@see HomePath::normalize()}. */
    public function normalizePath(string $path): string
    {
        return HomePath::normalize($path);
    }

    /** `$name` inside the home-relative directory `$dir`. */
    private function childPath(string $dir, string $name): string
    {
        return $this->normalizePath($dir === '' ? $name : $dir.'/'.$name);
    }

    /**
     * One Engine `FileEntry` as the fm SPA's row, or null for a link (only
     * files and directories are listed).
     *
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>|null
     */
    private function entryRow(array $entry, string $dirname): ?array
    {
        $name = Payload::string($entry['name'] ?? '');
        if ($name === '') {
            return null;
        }

        $type = Payload::string($entry['type'] ?? 'file');
        if ($type === 'link') {
            return null;
        }

        // The Engine's `path` is home-relative with a leading slash; the fm SPA
        // stores paths without it.
        $path = ltrim(Payload::string($entry['path'] ?? ''), '/');
        $timestamp = Payload::int($entry['mtime'] ?? null) ?? time();

        if ($type === 'dir') {
            return $this->directoryRow($path, $name, $dirname, $timestamp, Payload::bool($entry['has_subdirectories'] ?? null) ?? false);
        }

        return $this->fileRow($path, $name, $dirname, Payload::int($entry['size'] ?? null) ?? 0, $timestamp);
    }

    /**
     * @return array<string, mixed>
     */
    private function directoryRow(string $path, string $basename, string $dirname, ?int $timestamp = null, bool $hasSubdirectories = false): array
    {
        return [
            'type' => 'dir',
            'path' => $path,
            'basename' => $basename,
            'dirname' => $dirname,
            'timestamp' => $timestamp ?? time(),
            'visibility' => true,
            'props' => ['hasSubdirectories' => $hasSubdirectories],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function fileRow(string $path, string $basename, string $dirname, int $size, ?int $timestamp = null): array
    {
        return [
            'type' => 'file',
            'path' => $path,
            'basename' => $basename,
            'dirname' => $dirname,
            'filename' => $basename,
            'extension' => $this->extension($basename),
            'size' => $size,
            'timestamp' => $timestamp ?? time(),
            'visibility' => true,
        ];
    }

    /**
     * A `"` cannot travel in the multipart `filename` header, and the Engine's upload stages a file under its name plus
     * a suffix, so it takes shorter names than a folder holds. Such a name is uploaded under a temporary one and moved.
     *
     * @param  resource|string  $contents
     * @return bool false when a folder already holds the name
     */
    private function writeFile(FilesApi $api, Application $application, string $dir, string $name, $contents): bool
    {
        if (preg_match('/["\r\n]/', $name) !== 1 && strlen($name) <= self::ENGINE_UPLOAD_NAME_BYTES) {
            $api->upload($application->engineProject(), $this->enginePath($dir), $contents, $name);

            return true;
        }

        $full = $this->childPath($dir, $name);
        if ($this->isFolder($api, $application, $full)) {
            return false;
        }

        $temporaryName = '.panelalpha-upload-'.bin2hex(random_bytes(8));
        $temporary = $this->childPath($dir, $temporaryName);
        $api->upload($application->engineProject(), $this->enginePath($dir), $contents, $temporaryName);

        try {
            $api->move($application->engineProject(), $this->enginePath($temporary), $this->enginePath($full));
        } catch (EngineRequestException $e) {
            $this->discard($api, $application, $temporary);

            throw $e;
        }

        return true;
    }

    /** `files/mv` nests a file into a folder of the same name instead of replacing it. */
    private function isFolder(FilesApi $api, Application $application, string $path): bool
    {
        try {
            $type = Payload::string($api->stat($application->engineProject(), $this->enginePath($path))['type'] ?? '');
        } catch (EngineRequestException $e) {
            if ($e->engineStatus !== 404) {
                throw $e;
            }

            return false;
        }

        return $type !== '' && $type !== 'file';
    }

    /**
     * Whether a home-relative path is a folder, or a link to one; a missing
     * path (Engine 404) is not.
     */
    private function isDirectory(FilesApi $api, Application $application, string $path): bool
    {
        try {
            $entry = $api->stat($application->engineProject(), $this->enginePath($path));
        } catch (EngineRequestException $e) {
            if ($e->engineStatus !== 404) {
                throw $e;
            }

            return false;
        }

        $type = Payload::string($entry['type'] ?? '');

        return $type === 'dir' || ($type === 'link' && Payload::string($entry['target_type'] ?? '') === 'dir');
    }

    /** Remove an upload that never reached its name; a failed removal leaves a hidden temporary file. */
    private function discard(FilesApi $api, Application $application, string $path): void
    {
        try {
            $api->remove($application->engineProject(), $this->enginePath($path));
        } catch (EngineRequestException $e) {
            report($e);
        }
    }

    /** @param  string  $field  the request field the name came in, which a refusal is keyed by */
    private function assertFilename(string $name, string $field = 'name'): string
    {
        // PHP's upload part cuts a name at its last backslash. A name that is
        // not UTF-8 is refused: the Engine lists it with U+FFFD, so the file
        // could never be opened, renamed or deleted from the panel.
        if (
            $name === '' || $name === '.' || $name === '..'
            || strlen($name) > self::MAX_NAME_BYTES
            || str_contains($name, '/') || str_contains($name, '\\') || str_contains($name, "\0")
            || ! mb_check_encoding($name, 'UTF-8')
            // A control character (a newline) is refused by the Engine as an
            // "Invalid path" on a field the caller never sent.
            || preg_match('/[\x00-\x1F\x7F]/', $name) === 1
        ) {
            throw ValidationException::withMessages([$field => ['Invalid file name.']]);
        }

        return $name;
    }

    /**
     * The fm SPA stores `uploadMaxFilesize` in bytes (its default is
     * `1024*1024*1024`), so convert the configured/ini value.
     */
    private function uploadMaxFilesize(): int
    {
        $configured = Payload::int(config('client-area.upload_max_bytes', 0)) ?? 0;
        if ($configured > 0) {
            return $configured;
        }

        return $this->toBytes((string) ini_get('upload_max_filesize'));
    }

    private function toBytes(string $value): int
    {
        $value = trim($value);
        if ($value === '') {
            return 0;
        }

        $unit = strtolower(substr($value, -1));
        $number = (int) $value;

        return match ($unit) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => (int) $value,
        };
    }
}
