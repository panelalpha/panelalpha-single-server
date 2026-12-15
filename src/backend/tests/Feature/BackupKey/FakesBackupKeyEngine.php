<?php

namespace Tests\Feature\BackupKey;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * A stateful fake of the backup key routes of one or more Engines, by host:
 * `GET system/info` (the feature list), `GET`/`PUT /system/backup-key` and
 * `DELETE /system/backup-key/{fingerprint}`, holding keys as an Engine does
 * (the last one set is current, the others are kept as earlier keys, 16 at
 * most) and answering fingerprints only. An Engine that lists
 * `backup_key_reading_only` takes `current: false` (the key joins the earlier
 * ones and its current key stays); one that does not ignores the field and
 * makes the key current, as the Engine before it does.
 */
trait FakesBackupKeyEngine
{
    /** @var array<string, array{features: list<string>, version: string, current: ?string, keys: array<string, string>, unreadable: bool, down: bool}> by host */
    protected array $engines = [];

    /** @var list<array{host: string, method: string, path: string, key: ?string, current: mixed}> every backup key call, in order; `current` is the field as it was sent (null: not sent) */
    protected array $keyCalls = [];

    private bool $enginesFaked = false;

    /**
     * @param  list<string>  $features
     */
    protected function fakeEngine(string $host = 'engine.example.com', array $features = ['backup_manifest_key'], string $version = '2.5.0'): void
    {
        $this->engines[$host] = ['features' => $features, 'version' => $version, 'current' => null, 'keys' => [], 'unreadable' => false, 'down' => false];
        Cache::flush();
        if ($this->enginesFaked) {
            return;
        }
        // One stub for every host: Laravel runs each registered stub for a request.
        $this->enginesFaked = true;
        // Engine: core/app/Http/Resources/BackupKeyResource.php:18-25 (each answer of engineAnswer() cites the code that builds it)
        Http::fake(fn (Request $request) => $this->engineAnswer($request));
    }

    /** The Engine now lists other features (an update), and the panel reads it again. */
    protected function engineLists(string $host, string ...$features): void
    {
        $this->engines[$host]['features'] = array_values($features);
        Cache::flush();
    }

    protected static function fingerprintOf(string $encoded): string
    {
        return substr(hash('sha256', (string) base64_decode($encoded, true)), 0, 16);
    }

    /**
     * @return list<string> the keys (base64) the Engine was sent, in order
     */
    protected function keysSentTo(string $host = 'engine.example.com'): array
    {
        return array_values(array_filter(array_map(
            static fn (array $call): ?string => $call['host'] === $host && $call['method'] === 'PUT' ? $call['key'] : null,
            $this->keyCalls,
        )));
    }

    /**
     * @return list<array{0: string, 1: mixed}> each key the Engine was sent with the `current` sent beside it (null: none), in order
     */
    protected function keysSentWithCurrent(string $host = 'engine.example.com'): array
    {
        $sent = [];
        foreach ($this->keyCalls as $call) {
            if ($call['host'] === $host && $call['method'] === 'PUT') {
                $sent[] = [(string) $call['key'], $call['current']];
            }
        }

        return $sent;
    }

    private function engineAnswer(Request $request): mixed
    {
        $host = (string) parse_url($request->url(), PHP_URL_HOST);
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        if (! isset($this->engines[$host])) {
            // Defensive (not an Engine shape): a host no test Engine answers on is a test bug
            return Http::response(['message' => 'unexpected host '.$host], 500);
        }
        if ($this->engines[$host]['down']) {
            // Defensive (not an Engine shape): an Engine that answers nothing useful, as one that is restarting
            return Http::response(['message' => 'Server Error'], 500);
        }
        if ($path === '/api/system/info') {
            // Engine: core/app/Http/Controllers/SystemController.php:45 -> info, `features` from core/app/Lib/Host/ApiFeatures.php:71
            return Http::response(['data' => ['features' => $this->engines[$host]['features'], 'version' => $this->engines[$host]['version']]]);
        }
        if (! str_starts_with($path, '/api/system/backup-key')) {
            return $this->otherEngineAnswer($request, $host, $path);
        }

        $method = $request->method();
        $key = $method === 'PUT' ? (string) ($request->data()['encryption_key'] ?? '') : null;
        $this->keyCalls[] = ['host' => $host, 'method' => $method, 'path' => $path, 'key' => $key, 'current' => $method === 'PUT' ? ($request->data()['current'] ?? null) : null];

        if ($method === 'PUT' && $key !== null) {
            $fingerprint = self::fingerprintOf($key);
            if ($this->engines[$host]['unreadable']) {
                // Engine: core/app/Lib/Backup/ManifestKey/ManifestKeyring.php:128-132 (keys that do not open are replaced by the one given)
                $this->engines[$host] = ['keys' => [], 'current' => null, 'unreadable' => false] + $this->engines[$host];
            }
            if (! isset($this->engines[$host]['keys'][$fingerprint]) && count($this->engines[$host]['keys']) >= 16) {
                // Engine: core/app/Http/Controllers/SystemBackupKeyController.php:89 (409 `backup_keys_full`)
                return Http::response(['message' => 'This engine holds 16 backup keys already.', 'problems' => [['field' => 'encryption_key', 'code' => 'backup_keys_full', 'message' => 'This engine holds 16 backup keys already.']]], 409);
            }
            $this->engines[$host]['keys'][$fingerprint] ??= '2026-12-01T10:00:00Z';
            // Engine: core/app/Http/Controllers/SystemBackupKeyController.php:87 (`current: false` keeps the key for reading only), core/app/Http/Requests/BackupKeySetRequest.php:48; an Engine without `backup_key_reading_only` does not read the field
            $readingOnly = in_array('backup_key_reading_only', $this->engines[$host]['features'], true) && ($request->data()['current'] ?? true) === false;
            if (! $readingOnly) {
                $this->engines[$host]['current'] = $fingerprint;
            }
        }
        if ($method === 'DELETE') {
            $fingerprint = basename($path);
            if (! isset($this->engines[$host]['keys'][$fingerprint])) {
                // Engine: core/app/Http/Controllers/SystemBackupKeyController.php:127 (404 `backup_key_not_found`)
                return Http::response(['message' => 'This engine holds no backup key with that fingerprint.', 'problems' => [['field' => 'fingerprint', 'code' => 'backup_key_not_found', 'message' => 'This engine holds no backup key with that fingerprint.']]], 404);
            }
            unset($this->engines[$host]['keys'][$fingerprint]);
            if ($this->engines[$host]['current'] === $fingerprint) {
                $this->engines[$host]['current'] = null;
            }
        }

        $state = $this->engines[$host];
        if ($state['unreadable']) {
            // Engine: core/app/Lib/Backup/ManifestKey/ManifestKeyring.php:89-91 (describe: the stored keys do not open)
            return Http::response(['data' => ['set' => false, 'fingerprint' => null, 'set_at' => null, 'cipher' => 'xchacha20-poly1305-ietf', 'earlier' => [], 'unreadable' => true]]);
        }
        $earlier = [];
        foreach ($state['keys'] as $fingerprint => $setAt) {
            // Engine: core/app/Lib/Backup/ManifestKey/ManifestKeyring.php:94-95 (a fingerprint of digits only is a string again)
            $fingerprint = (string) $fingerprint;
            if ($fingerprint !== $state['current']) {
                $earlier[] = ['fingerprint' => $fingerprint, 'set_at' => $setAt];
            }
        }

        // Engine: core/app/Http/Resources/BackupKeyResource.php:18-25 -> {set, fingerprint, set_at, cipher, earlier, unreadable}
        return Http::response(['data' => [
            'set' => $state['current'] !== null,
            'fingerprint' => $state['current'],
            'set_at' => $state['current'] === null ? null : $state['keys'][$state['current']],
            'cipher' => 'xchacha20-poly1305-ietf',
            'earlier' => $earlier,
            'unreadable' => false,
        ]]);
    }

    /** A request to an Engine beside the backup key routes; a test that makes one overrides this. */
    protected function otherEngineAnswer(Request $request, string $host, string $path): mixed
    {
        // Defensive (not an Engine shape): a request no test expected is a test bug
        return Http::response(['message' => 'unexpected '.$request->method().' '.$path], 500);
    }
}
