<?php

namespace PanelAlpha\Community\Http\Controllers;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use PanelAlpha\ClientArea\BackupKey\BackupKeyEndpoint;
use PanelAlpha\ClientArea\BackupKey\BackupKeyExportCode;
use PanelAlpha\ClientArea\BackupKey\EngineBackupKeyUsage;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * Settings > Backup key of a single-user panel: the owner makes the panel's
 * backup key, keeps a copy of it, rotates it and brings it back on a fresh
 * panel ({@see \PanelAlpha\ClientArea\BackupKey\BackupKeys}). A paid edition
 * has the same settings in its Admin Area; both send the same requests and
 * read the same state ({@see BackupKeyEndpoint}).
 */
class BackupKeyController extends Controller
{
    public function show(BackupKeyEndpoint $endpoint): JsonResponse
    {
        return $endpoint->show();
    }

    public function enable(BackupKeyEndpoint $endpoint): JsonResponse
    {
        return $endpoint->enable();
    }

    public function rotate(BackupKeyEndpoint $endpoint): JsonResponse
    {
        return $endpoint->rotate();
    }

    public function sync(BackupKeyEndpoint $endpoint): JsonResponse
    {
        return $endpoint->sync();
    }

    public function import(Request $request, BackupKeyEndpoint $endpoint): JsonResponse
    {
        return $endpoint->import($request);
    }

    public function forget(string $fingerprint, BackupKeyEndpoint $endpoint, EngineBackupKeyUsage $usage): JsonResponse
    {
        return $endpoint->forget($fingerprint, $usage->of(...));
    }

    /**
     * What still needs one key, counted when the removal dialog opens: the
     * Engine's own backups and kept backups sealed with it, and how many it
     * cannot tell ({@see EngineBackupKeyUsage}).
     */
    public function usage(string $fingerprint, BackupKeyEndpoint $endpoint, EngineBackupKeyUsage $usage): JsonResponse
    {
        // A fingerprint neither the panel nor an Engine keeps: the same 404 as its removal.
        return $endpoint->unknown($fingerprint) ?? $endpoint->usage($usage, $fingerprint);
    }

    /**
     * The recovery file, behind the route's password confirmation and, for an
     * owner with two-factor authentication, the authenticator's code
     * ({@see BackupKeyExportCode}).
     */
    public function export(Request $request, BackupKeyEndpoint $endpoint, BackupKeyExportCode $code): JsonResponse
    {
        $user = $request->user();
        if ($user instanceof Authenticatable) {
            $code->check($request, $user);
        }

        return $endpoint->export($user instanceof Model ? Payload::nullableString($user->getAttribute('email')) : null);
    }
}
