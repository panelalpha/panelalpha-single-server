<?php

namespace Tests\Unit\Packages\EngineClient;

use PanelAlpha\EngineClient\Support\StoreTestFailure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The Engine's backup store test message ({@see StoreTestFailure}): a refused
 * login and an unreachable server are told apart, and the storage's own error
 * comes without the driver, host and location the Engine puts first.
 */
final class StoreTestFailureTest extends TestCase
{
    /**
     * @return array<string, array{string, string|null, string}>
     */
    public static function messages(): array
    {
        return [
            'sftp password' => [
                'sftp backup.example.com:22 /upload: Backup storage is not writable: Unable to authenticate using a password.',
                StoreTestFailure::LOGIN_REFUSED,
                'Backup storage is not writable: Unable to authenticate using a password.',
            ],
            'sftp key' => [
                'sftp backup.example.com:2222 /upload: Backup storage is not writable: Unable to authenticate using a private key.',
                StoreTestFailure::LOGIN_REFUSED,
                'Backup storage is not writable: Unable to authenticate using a private key.',
            ],
            'ftps login' => [
                'ftps backup.example.com:21 /: Backup storage is not writable: Unable to login/authenticate with FTP',
                StoreTestFailure::LOGIN_REFUSED,
                'Backup storage is not writable: Unable to login/authenticate with FTP',
            ],
            's3 key' => [
                's3 https://s3.example.com my-bucket: Backup storage is not writable: Error executing "PutObject": InvalidAccessKeyId',
                StoreTestFailure::LOGIN_REFUSED,
                'Backup storage is not writable: Error executing "PutObject": InvalidAccessKeyId',
            ],
            'sftp host' => [
                'sftp backup.example.com:22 /upload: Backup storage is not writable: Unable to connect to host: backup.example.com',
                StoreTestFailure::UNREACHABLE,
                'Backup storage is not writable: Unable to connect to host: backup.example.com',
            ],
            'ftp host' => [
                'ftp backup.example.com:21 /upload: Backup storage is not writable: Unable to connect to host backup.example.com at port 21.',
                StoreTestFailure::UNREACHABLE,
                'Backup storage is not writable: Unable to connect to host backup.example.com at port 21.',
            ],
            'local folder' => [
                'local /backups: Backup storage root is not writable: /backups',
                null,
                'Backup storage root is not writable: /backups',
            ],
            'not an Engine probe answer' => [
                'The backup container is in use.',
                null,
                'The backup container is in use.',
            ],
        ];
    }

    #[DataProvider('messages')]
    public function test_the_failure_is_told_apart_and_its_reason_loses_the_target(string $message, ?string $kind, string $reason): void
    {
        $this->assertSame($kind, StoreTestFailure::kind($message));
        $this->assertSame($reason, StoreTestFailure::reason($message));
    }
}
