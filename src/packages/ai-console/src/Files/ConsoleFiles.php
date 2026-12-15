<?php

namespace PanelAlpha\AiConsole\Files;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The images of a console conversation, on the private `local` disk under
 * `ai-console/<conversation id>/`: the screenshots a user attaches (sent to the
 * model as laravel/ai image attachments) and the images an Engine tool answers
 * with (shown in the console; the model reads the tool's text). They are served
 * only to the conversation's owner and go with the conversation.
 */
final class ConsoleFiles
{
    public const DISK = 'local';

    /** The marker a tool result carries for an image the console shows: `[image:<name>]`. */
    public const MARKER = '[image:%s]';

    public const IMAGE_TYPES = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
    ];

    /** The largest image kept from a tool result, in bytes. */
    private const MAX_TOOL_IMAGE_BYTES = 5 * 1024 * 1024;

    public static function directory(string $conversationId): string
    {
        return 'ai-console/'.$conversationId;
    }

    /** Keep an uploaded image; answers its path on the disk. */
    public function storeUpload(string $conversationId, UploadedFile $file): string
    {
        $extension = self::IMAGE_TYPES[(string) $file->getMimeType()] ?? 'png';
        $name = 'upload-'.Str::uuid7().'.'.$extension;
        Storage::disk(self::DISK)->putFileAs(self::directory($conversationId), $file, $name);

        return self::directory($conversationId).'/'.$name;
    }

    /** Keep a base64 image a tool answered with; answers its file name, or null when it is not one. */
    public function storeToolImage(string $conversationId, string $base64, string $mimeType): ?string
    {
        $extension = self::IMAGE_TYPES[strtolower($mimeType)] ?? null;
        $bytes = base64_decode($base64, true);
        if ($extension === null || $bytes === false || $bytes === '' || strlen($bytes) > self::MAX_TOOL_IMAGE_BYTES) {
            return null;
        }

        $name = 'tool-'.Str::uuid7().'.'.$extension;
        Storage::disk(self::DISK)->put(self::directory($conversationId).'/'.$name, $bytes);

        return $name;
    }

    /** The disk path of a conversation's file, or null for a name that is not one of its files. */
    public function path(string $conversationId, string $name): ?string
    {
        if (preg_match('/^(upload|tool)-[0-9a-f-]{36}\.(png|jpg|gif|webp)$/', $name) !== 1) {
            return null;
        }

        $path = self::directory($conversationId).'/'.$name;

        return Storage::disk(self::DISK)->exists($path) ? $path : null;
    }

    public function forget(string $conversationId): void
    {
        Storage::disk(self::DISK)->deleteDirectory(self::directory($conversationId));
    }
}
