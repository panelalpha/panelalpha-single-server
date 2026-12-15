<?php

namespace PanelAlpha\ClientArea\Http\Presenters;

use PanelAlpha\ClientArea\Support\Payload;

/**
 * Shapes the Engine `E:/usage` summary the way the CA reads it (old
 * `ServerAccountController::usage`).
 *
 * The Engine calls disk usage `storage`; the CA reads `disk_usage`. Every
 * metric the old panel returned is present, with `{usage: 0, maximum: null}`
 * when the Engine has none (placeholders, never missing keys).
 */
final class UsagePresenter
{
    /**
     * The metrics the old panel always returned.
     *
     * @var list<string>
     */
    private const METRICS = [
        'instances',
        'disk_usage',
        'bandwidth',
        'addon_domains',
        'subdomains',
        'aliases',
        'email_accounts',
        'mailing_lists',
        'autoresponders',
        'forwarders',
        'email_filters',
        'ftp_accounts',
        'sftp_accounts',
        'mysql_databases',
    ];

    /**
     * Engine MB → the CA's bytes; `-1` and null mean unlimited (null).
     */
    private function megabytesToBytes(mixed $value): ?int
    {
        $megabytes = Payload::limit($value);

        return $megabytes === null ? null : $megabytes * 1024 * 1024;
    }

    /**
     * @param  array<string, mixed>  $usage  Engine `E:/usage` body (bare JSON)
     * @param  array<string, array{usage: int|null, maximum: int|null}>|null  $email  the service's e-mail server metrics, null without one
     * @return array{data: array<string, mixed>, supported_metrics: array<string, bool>}
     */
    public function present(array $usage, ?array $email = null): array
    {
        // Engine `storage` is the CA's `disk_usage` in **MB**, with `-1`
        // unlimited (Lib/Usage/ProjectUsage.php:44-46); the CA reads bytes and
        // null for unlimited.
        if (array_key_exists('storage', $usage)) {
            /** @var mixed $rawStorage */
            $rawStorage = $usage['storage'] ?? null;
            $storage = is_array($rawStorage) ? $rawStorage : [];
            $usage['disk_usage'] = [
                'usage' => $this->megabytesToBytes($storage['usage'] ?? null),
                'maximum' => $this->megabytesToBytes($storage['maximum'] ?? null),
            ];
        }

        // Engine-only keys the CA does not read.
        unset($usage['storage'], $usage['logs']);

        foreach (self::METRICS as $metric) {
            if (! array_key_exists($metric, $usage)) {
                $usage[$metric] = ['usage' => 0, 'maximum' => null];
            }
        }

        // Every Engine maximum is -1 when unlimited (`ResourceLimit::UNLIMITED`);
        // the CA shows `∞` only for null (`Payload::limit()`).
        foreach (array_keys($usage) as $metric) {
            /** @var mixed $value */
            $value = $usage[$metric];
            if (is_array($value) && array_key_exists('maximum', $value)) {
                $value['maximum'] = Payload::limit($value['maximum']);
                $usage[$metric] = $value;
            }
        }

        // The e-mail server's figures replace the Engine's placeholders.
        foreach ($email ?? [] as $metric => $value) {
            $usage[$metric] = $value;
        }

        return [
            'data' => $usage,
            'supported_metrics' => [
                'bandwidth' => true,
                'addon_domains' => true,
                'subdomains' => true,
                // No aliases on the Engine; e-mail only from the service's
                // e-mail server, storage only when that server reports it.
                'aliases' => false,
                'email_accounts' => $email !== null,
                'email_storage' => $email !== null && array_key_exists('email_storage', $email),
                'ftp_accounts' => true,
                'sftp_accounts' => true,
                'mysql_databases' => true,
            ],
        ];
    }
}
