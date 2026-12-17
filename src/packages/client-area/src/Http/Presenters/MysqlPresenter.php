<?php

namespace PanelAlpha\ClientArea\Http\Presenters;

use PanelAlpha\ClientArea\Support\Payload;

/**
 * Shapes Engine MySQL payloads the way the Client Area reads them (old
 * User\ServerAccount\Mysql resources).
 *
 * The Engine names the size `size_bytes`; the CA reads `disk_usage`.
 */
final class MysqlPresenter
{
    /**
     * @param  array<string, mixed>  $database  Engine MysqlDatabaseResource
     * @return array<string, mixed>
     */
    public function database(array $database): array
    {
        $row = [
            'database' => $database['database'] ?? '',
            'disk_usage' => $database['size_bytes'] ?? null,
            'created_at' => $database['created_at'] ?? null,
            'updated_at' => $database['updated_at'] ?? null,
        ];
        // A server whose phpMyAdmin opens one database (Plesk) gives each its
        // id; the CA sends it back as the phpMyAdmin `database_id`.
        $id = Payload::int($database['id'] ?? null);
        if ($id !== null) {
            $row['id'] = $id;
        }

        return $row;
    }

    /**
     * @param  list<array<string, mixed>>  $databases
     * @return list<array<string, mixed>>
     */
    public function databases(array $databases): array
    {
        return array_map(fn (array $db) => $this->database($db), $databases);
    }

    /**
     * @param  array<string, mixed>  $user  Engine MysqlUserResource
     * @return array<string, mixed>
     */
    public function user(array $user): array
    {
        /** @var mixed $rawDatabases */
        $rawDatabases = $user['databases'] ?? null;
        $databases = is_array($rawDatabases) ? $rawDatabases : [];

        return [
            'user' => $user['user'] ?? '',
            'databases' => array_values(array_filter($databases, 'is_string')),
            'created_at' => $user['created_at'] ?? null,
            'updated_at' => $user['updated_at'] ?? null,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $users
     * @return list<array<string, mixed>>
     */
    public function users(array $users): array
    {
        return array_map(fn (array $u) => $this->user($u), $users);
    }
}
