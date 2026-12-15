<?php

namespace PanelAlpha\EngineClient\Support;

/**
 * Why the Engine's backup store test failed. Its 422 `message` is one line:
 * the driver, host and location, then the storage's own error
 * (`sftp backup.example.com:22 /upload: Backup storage is not writable:
 * Unable to authenticate using a password.`), secrets masked. Facts only:
 * the caller words them.
 *
 * Engine: core/app/Lib/Backup/StorageProbe.php:53-70 (`answer`, `target`),
 * core/app/Integrations/Storage/Ftp.php:182-193 (`test`); the reasons are
 * league/flysystem-sftp-v3 `UnableToAuthenticate` / `UnableToConnectToSftpHost`,
 * league/flysystem-ftp `UnableToAuthenticate` / `UnableToConnectToFtpHost` and
 * the S3 error codes.
 */
final class StoreTestFailure
{
    /** The server refused the username, the password or the key. */
    public const string LOGIN_REFUSED = 'login_refused';

    /** No connection to the server at the host and port. */
    public const string UNREACHABLE = 'unreachable';

    private const array LOGIN_REFUSED_TEXTS = [
        'Unable to authenticate using a password',
        'Unable to authenticate using a private key',
        'Unable to authenticate using an SSH agent',
        'Unable to login/authenticate with FTP',
        'InvalidAccessKeyId',
        'SignatureDoesNotMatch',
    ];

    private const array UNREACHABLE_TEXTS = [
        'Unable to connect to host',
    ];

    /**
     * {@see self::LOGIN_REFUSED}, {@see self::UNREACHABLE}, or null for any
     * other failure.
     */
    public static function kind(string $message): ?string
    {
        foreach ([self::LOGIN_REFUSED => self::LOGIN_REFUSED_TEXTS, self::UNREACHABLE => self::UNREACHABLE_TEXTS] as $kind => $texts) {
            foreach ($texts as $text) {
                if (str_contains($message, $text)) {
                    return $kind;
                }
            }
        }

        return null;
    }

    /**
     * The storage's own error without the driver, host and location the
     * Engine puts first; any other text as it is.
     */
    public static function reason(string $message): string
    {
        if (preg_match('/^(?:local|s3|ftps?|sftp)[ :]/', $message) !== 1) {
            return $message;
        }

        // A host's port follows its colon directly, so ": " ends the target.
        $end = strpos($message, ': ');

        return $end === false ? $message : trim(substr($message, $end + 2));
    }
}
