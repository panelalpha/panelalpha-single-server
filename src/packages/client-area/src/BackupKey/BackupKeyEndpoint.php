<?php

namespace PanelAlpha\ClientArea\BackupKey;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * The backup key's HTTP answers, the same in every edition: the Client Area's
 * settings of a single-user panel and the Admin Area's settings of a paid one
 * send the same requests and read the same state ({@see BackupKeys::status()}).
 * Each edition's controller owns its route, its gate and its guard for the
 * export; this class owns the bodies.
 *
 * No answer but {@see export()} holds a key, and no request but
 * {@see import()} carries one.
 */
final class BackupKeyEndpoint
{
    public function __construct(private readonly BackupKeys $keys) {}

    /**
     * @param  array<string, mixed>  $extra
     */
    public function show(array $extra = []): JsonResponse
    {
        return new JsonResponse(['data' => $this->keys->status()] + $extra);
    }

    public function enable(): JsonResponse
    {
        return $this->answer(fn () => $this->keys->enable());
    }

    public function rotate(): JsonResponse
    {
        return $this->answer(fn () => $this->keys->rotate());
    }

    /** Ask every Engine again now, and give each what it lacks. */
    public function sync(): JsonResponse
    {
        return $this->answer(fn () => $this->keys->sync());
    }

    public function import(Request $request): JsonResponse
    {
        /** @var array{key: string} $data */
        $data = Validator::make($request->all(), ['key' => ['required', 'string', 'max:20000']])->validate();

        try {
            $imported = $this->keys->import($data['key']);
        } catch (BackupKeyRefusal $e) {
            return self::refused($e);
        }

        return $this->show(['imported' => $imported]);
    }

    /**
     * @param  (Closure(string): array<string, mixed>)|null  $usage  what still needs the key ({@see BackupKeys::forget()})
     */
    public function forget(string $fingerprint, ?Closure $usage = null): JsonResponse
    {
        return $this->answer(fn () => $this->keys->forget($fingerprint, $usage));
    }

    /**
     * What still needs one key on a panel with no backup stores of its own:
     * the Engines' own backups sealed with it, and what could not be told
     * ({@see EngineBackupKeyUsage}). Counted when the removal dialog opens.
     */
    public function usage(EngineBackupKeyUsage $usage, string $fingerprint): JsonResponse
    {
        // Anything but a fingerprint (16 hex characters) is the removal's 404
        // too. One the panel no longer holds is still counted, as in the
        // Admin Area.
        if (! BackupKey::isFingerprint($fingerprint)) {
            return self::refused(new BackupKeyRefusal(BackupKeyRefusal::KEY_NOT_FOUND, 'fingerprint'));
        }

        return new JsonResponse(['data' => $usage->of($fingerprint)]);
    }

    /**
     * The 404 a key's removal answers, for a fingerprint neither the panel
     * nor an Engine keeps ({@see BackupKeys::knows()}); null for one it can
     * name.
     */
    public function unknown(string $fingerprint): ?JsonResponse
    {
        return $this->keys->knows($fingerprint) ? null : self::refused(new BackupKeyRefusal(BackupKeyRefusal::KEY_NOT_FOUND, 'fingerprint'));
    }

    /**
     * The recovery file: the keys themselves. The caller has checked who asks
     * (a confirmed password, a browser session) and names them in `$by`, kept
     * with the time of the export; the answer is never cached.
     */
    public function export(?string $by = null): JsonResponse
    {
        try {
            $file = $this->keys->export($by);
        } catch (BackupKeyRefusal $e) {
            return self::refused($e);
        }

        return (new JsonResponse(['data' => $file]))->header('Cache-Control', 'no-store, private')->header('Pragma', 'no-cache');
    }

    /** The fingerprint of the current key, for an activity entry. */
    public function fingerprint(): ?string
    {
        return Payload::nullableString($this->keys->status()['fingerprint']);
    }

    /**
     * @param  callable(): void  $action
     */
    private function answer(callable $action): JsonResponse
    {
        try {
            $action();
        } catch (BackupKeyRefusal $e) {
            return self::refused($e);
        }

        return $this->show();
    }

    private static function refused(BackupKeyRefusal $e): JsonResponse
    {
        return new JsonResponse([
            'message' => $e->getMessage(),
            'code' => $e->reason,
            'errors' => [$e->field => [$e->getMessage()]],
        ], $e->status());
    }
}
