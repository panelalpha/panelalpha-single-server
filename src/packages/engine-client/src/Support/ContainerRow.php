<?php

namespace PanelAlpha\EngineClient\Support;

/**
 * One container of `GET /projects/{username}/containers`, in the shape the
 * Engine 2.5.0 `Container` schema documents (Engine:
 * core/app/Http/Resources/ContainerResource.php): `name`, `service`, `status`
 * (Docker's state), `status_text` (as `docker ps` words it), `health` (null
 * without a healthcheck), `image`, `created_at` (ISO 8601, UTC, or null) and
 * `exit_code`. An Engine since 2.5.1 also answers `ports`.
 *
 * An Engine before 2.5.0 answers compose's own `ps --format json` row
 * (`Name`, `Service`, `State`, ...); it is read into the same shape, so
 * nothing past {@see \PanelAlpha\EngineClient\Api\ContainersApi::list()}
 * reads the compose keys.
 *
 * A compose row with `Publishers` (Engine 2.4.0) also gets `ports`. A row
 * that says nothing of its ports has no `ports` key, so an unknown port list
 * stays different from `ports: []` (none published).
 */
final class ContainerRow
{
    /** How compose prints a container's creation time (`2026-11-20 10:00:00 +0000 UTC`). */
    private const string COMPOSE_CREATED_AT = 'Y-m-d H:i:s';

    /**
     * @param  array<string, mixed>  $row
     * @return array{name: string, service: string, status: string, status_text: string, health: string|null, image: string, created_at: string|null, exit_code: int, ports?: list<array{target_port: int, published_port: int, protocol: string, host_ip: string|null}>}
     */
    public static function of(array $row): array
    {
        // A documented row has `service`; a row without it is compose's.
        if (! array_key_exists('service', $row)) {
            return self::fromCompose($row);
        }

        $container = [
            'name' => Payload::string($row['name'] ?? null),
            'service' => Payload::string($row['service'] ?? null),
            'status' => Payload::string($row['status'] ?? null),
            'status_text' => Payload::string($row['status_text'] ?? null),
            'health' => self::nonEmpty($row['health'] ?? null),
            'image' => Payload::string($row['image'] ?? null),
            'created_at' => self::nonEmpty($row['created_at'] ?? null),
            'exit_code' => Payload::int($row['exit_code'] ?? null) ?? 0,
        ];

        if (is_array($row['ports'] ?? null)) {
            $container['ports'] = array_map(static fn (array $port): array => [
                'target_port' => Payload::int($port['target_port'] ?? null) ?? 0,
                'published_port' => Payload::int($port['published_port'] ?? null) ?? 0,
                'protocol' => self::nonEmpty($port['protocol'] ?? null) ?? 'tcp',
                'host_ip' => self::nonEmpty($port['host_ip'] ?? null),
            ], Payload::objects($row['ports']));
        }

        return $container;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{name: string, service: string, status: string, status_text: string, health: string|null, image: string, created_at: string|null, exit_code: int, ports?: list<array{target_port: int, published_port: int, protocol: string, host_ip: string|null}>}
     */
    private static function fromCompose(array $row): array
    {
        $container = [
            'name' => Payload::string($row['Name'] ?? null),
            'service' => Payload::string($row['Service'] ?? null),
            'status' => Payload::string($row['State'] ?? null),
            'status_text' => Payload::string($row['Status'] ?? null),
            'health' => self::nonEmpty($row['Health'] ?? null),
            'image' => Payload::string($row['Image'] ?? null),
            'created_at' => self::composeCreatedAt(Payload::string($row['CreatedAt'] ?? null)),
            'exit_code' => Payload::int($row['ExitCode'] ?? null) ?? 0,
        ];

        // Compose prints `"Publishers": null` for a container without ports in some versions: the key is there, so it is "none", not "unknown".
        if (array_key_exists('Publishers', $row) && ($row['Publishers'] === null || is_array($row['Publishers']))) {
            $container['ports'] = self::ports(Payload::objects($row['Publishers']));
        }

        return $container;
    }

    /**
     * @param  list<array<string, mixed>>  $publishers
     * @return list<array{target_port: int, published_port: int, protocol: string, host_ip: string|null}>
     */
    private static function ports(array $publishers): array
    {
        return array_map(static fn (array $publisher): array => [
            'target_port' => Payload::int($publisher['TargetPort'] ?? null) ?? 0,
            'published_port' => Payload::int($publisher['PublishedPort'] ?? null) ?? 0,
            'protocol' => self::nonEmpty($publisher['Protocol'] ?? null) ?? 'tcp',
            'host_ip' => self::nonEmpty($publisher['URL'] ?? null),
        ], $publishers);
    }

    /** A health or a time; an empty one is none, as the Engine answers it. */
    private static function nonEmpty(mixed $value): ?string
    {
        $text = Payload::nullableString($value);

        return $text === null || $text === '' ? null : $text;
    }

    /** Compose's `2026-11-20 10:00:00 +0000 UTC` as `2026-11-20T10:00:00Z`, as the Engine converts it. */
    private static function composeCreatedAt(string $printed): ?string
    {
        $created = \DateTimeImmutable::createFromFormat('!'.self::COMPOSE_CREATED_AT, substr($printed, 0, 19), new \DateTimeZone('UTC'));

        return $created === false ? null : $created->format('Y-m-d\TH:i:s\Z');
    }
}
