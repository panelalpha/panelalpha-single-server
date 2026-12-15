<?php

namespace App\Support;

use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * Which rows of the `sessions` table are a user's Client Area sign-ins.
 *
 * `sessions.user_id` is the id of the request's default guard. On the paid
 * editions the Admin Area signs admins in on its own session guard in the
 * same table, and its requests run under `auth:admin`, so an admin's session
 * carries the ADMIN's id in that column: admin 1 and user 1 (different people
 * on a Multi Server panel) meet there. The payload
 * tells them apart: a session signed in on another guard is not the user's
 * unless it is also signed in as the user on a Client Area guard, and then
 * only that sign-in in it is the user's.
 */
final class ClientAreaSessions
{
    /**
     * The user's session rows, each with `id`, `user_id`, `ip_address`,
     * `user_agent` and `payload`. `$query` narrows the rows (e.g. one id).
     * With `$everyRow` the rows another guard wrote (the column holds another
     * id) are read too, to find a session signed in as the user and an admin.
     *
     * @param  (\Closure(\Illuminate\Database\Query\Builder): mixed)|null  $query
     * @return list<object>
     */
    public static function ofUser(int|string $userId, ?\Closure $query = null, bool $everyRow = false): array
    {
        $rows = DB::table('sessions')->select(['id', 'user_id', 'ip_address', 'user_agent', 'payload']);
        $everyRow ? $rows->whereNotNull('user_id') : $rows->where('user_id', $userId);
        if ($query !== null) {
            $query($rows);
        }

        $found = [];
        foreach ($rows->lazyById(500, 'id') as $row) {
            if (! is_object($row)) {
                continue;
            }
            if (self::belongsTo($row, $userId)) {
                $found[] = $row;
            }
        }

        return $found;
    }

    /**
     * End the user's sign-in in these rows (from {@see ofUser}): a row that
     * is only the user's is deleted; a row signed in on another guard too (an
     * admin) keeps that sign-in and loses the user's.
     *
     * @param  list<object>  $rows
     */
    public static function end(array $rows): void
    {
        $deleted = [];
        foreach ($rows as $row) {
            $id = Payload::string($row->id ?? null);
            $data = self::decode(Payload::string($row->payload ?? null));
            if ($data === null || ! self::holdsOtherGuard($data)) {
                $deleted[] = $id;

                continue;
            }

            foreach (self::userGuards() as $guard) {
                unset($data[self::loginKey($guard)], $data['password_hash_'.$guard]);
            }
            DB::table('sessions')->where('id', $id)->update(['payload' => self::encode($data)]);
        }

        if ($deleted !== []) {
            DB::table('sessions')->whereIn('id', $deleted)->delete();
        }
    }

    private static function belongsTo(object $row, int|string $userId): bool
    {
        $own = Payload::string($row->user_id ?? null) === (string) $userId;
        $data = self::decode(Payload::string($row->payload ?? null));
        if ($data === null) {
            return $own;
        }

        foreach (self::userGuards() as $guard) {
            $id = $data[self::loginKey($guard)] ?? null;
            if ((is_int($id) || is_string($id)) && (string) $id === (string) $userId) {
                return true;
            }
        }

        return $own && ! self::holdsOtherGuard($data);
    }

    /**
     * The Client Area guards (Sanctum's stateful guards).
     *
     * @return list<string>
     */
    private static function userGuards(): array
    {
        $guards = [];
        foreach (Arr::wrap(config('sanctum.guard', ['web'])) as $name) {
            $guards[] = Payload::string($name);
        }

        return $guards;
    }

    /** The session key a session guard keeps its user's id under. */
    private static function loginKey(string $guard): string
    {
        if (config('auth.guards.'.$guard) !== null) {
            $instance = Auth::guard($guard);
            if ($instance instanceof SessionGuard) {
                return $instance->getName();
            }
        }

        return 'login_'.$guard.'_'.sha1(SessionGuard::class);
    }

    /**
     * Signed in on a session guard that is not a Client Area guard (the
     * Admin Area's `admin` guard, or any other one a package adds).
     *
     * @param  array<array-key, mixed>  $data
     */
    private static function holdsOtherGuard(array $data): bool
    {
        $userKeys = array_map(self::loginKey(...), self::userGuards());
        foreach ($data as $key => $value) {
            if ($value === null || ! is_string($key) || in_array($key, $userKeys, true)) {
                continue;
            }
            if (preg_match('/^login_.+_[0-9a-f]{40}$/', $key) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The database session handler stores `base64(data)`; the data is the
     * session's attributes as JSON (`session.serialization`), encrypted first
     * when `session.encrypt` is on. Null when the payload cannot be read.
     *
     * @return array<array-key, mixed>|null
     */
    private static function decode(string $payload): ?array
    {
        $data = base64_decode($payload, true);
        if ($data === false) {
            return null;
        }

        if (config('session.encrypt') === true) {
            try {
                $data = Crypt::decryptString($data);
            } catch (DecryptException) {
                return null;
            }
        }

        $decoded = json_decode($data, true);

        return is_array($decoded) ? $decoded : null;
    }

    /** @param  array<array-key, mixed>  $data */
    private static function encode(array $data): string
    {
        $json = (string) json_encode($data);

        return base64_encode(config('session.encrypt') === true ? Crypt::encryptString($json) : $json);
    }
}
