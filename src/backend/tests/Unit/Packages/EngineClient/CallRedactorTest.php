<?php

namespace Tests\Unit\Packages\EngineClient;

use PanelAlpha\EngineClient\Support\CallRedactor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The masking rule of the call log ({@see CallRedactor}): secret headers,
 * secret JSON keys at any depth, environment variable values, URL
 * credentials; binary bodies are not kept.
 */
final class CallRedactorTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function names(): array
    {
        return [
            'password' => ['password', true],
            'db_password' => ['db_password', true],
            'site_password' => ['SITE_PASSWORD', true],
            'passwd' => ['passwd', true],
            'pass' => ['pass', true],
            'smtp_pass' => ['smtp_pass', true],
            'passphrase' => ['ssh_passphrase', true],
            'secret' => ['client_secret', true],
            'secrets' => ['secrets', true],
            'token' => ['token', true],
            'git_token' => ['git_token', true],
            'access-token' => ['access-token', true],
            'key' => ['key', true],
            'private_key' => ['private_key', true],
            'api_key' => ['api_key', true],
            'apikey' => ['apikey', true],
            'X-Api-Key' => ['X-Api-Key', true],
            'encryption_key' => ['encryption_key', true],
            'git_deploy_key' => ['git_deploy_key', true],
            'license_key' => ['license_key', true],
            'credentials' => ['credentials', true],
            'authorization' => ['authorization', true],
            'key_fingerprint' => ['key_fingerprint', false],
            'keys' => ['keys', false],
            'token_count' => ['token_count', false],
            'password_generated' => ['password_generated', false],
            'monkey' => ['monkey', false],
            'username' => ['username', false],
            'domain' => ['domain', false],
            'empty' => ['', false],
        ];
    }

    #[DataProvider('names')]
    public function test_the_secret_name_rule(string $name, bool $secret): void
    {
        $this->assertSame($secret, CallRedactor::isSecretName($name));
    }

    public function test_secret_headers_are_masked_and_others_kept(): void
    {
        $this->assertSame([
            'Authorization' => ['[redacted]'],
            'Cookie' => ['[redacted]'],
            'set-cookie' => ['[redacted]', '[redacted]'],
            'X-Api-Key' => ['[redacted]'],
            'X-Auth-Token' => ['[redacted]'],
            'Accept' => ['application/json'],
            'Content-Type' => ['application/json'],
        ], CallRedactor::headers([
            'Authorization' => ['Bearer 7|abc'],
            'Cookie' => 'a=b',
            'set-cookie' => ['s=1', 't=2'],
            'X-Api-Key' => ['k'],
            'X-Auth-Token' => ['t'],
            'Accept' => ['application/json'],
            'Content-Type' => 'application/json',
        ]));
    }

    public function test_json_keys_are_masked_at_any_depth_whatever_their_value(): void
    {
        $body = json_encode([
            'data' => [
                ['name' => 'app', 'token' => 'abc', 'key_fingerprint' => 'SHA256:xx'],
                ['name' => 'db', 'credentials' => ['user' => 'u', 'password' => 'p']],
            ],
            'config' => ['smtp' => ['host' => 'mail.example.com', 'smtp_password' => 'p', 'port' => 587]],
            'encryption_key' => 'base64:AAAA',
            'password_generated' => true,
        ]);

        $this->assertSame([
            'data' => [
                ['name' => 'app', 'token' => '[redacted]', 'key_fingerprint' => 'SHA256:xx'],
                ['name' => 'db', 'credentials' => '[redacted]'],
            ],
            'config' => ['smtp' => ['host' => 'mail.example.com', 'smtp_password' => '[redacted]', 'port' => 587]],
            'encryption_key' => '[redacted]',
            'password_generated' => true,
        ], json_decode(CallRedactor::body((string) $body), true));
    }

    public function test_environment_variable_values_are_masked_whatever_their_names(): void
    {
        $masked = json_decode(CallRedactor::json(['env_vars' => ['APP_KEY' => 'base64:x', 'APP_NAME' => 'Shop', 'DEBUG' => false], 'env' => 'production']), true);

        $this->assertSame(['env_vars' => ['APP_KEY' => '[redacted]', 'APP_NAME' => '[redacted]', 'DEBUG' => '[redacted]'], 'env' => 'production'], $masked);
    }

    public function test_url_credentials_are_masked_in_any_text(): void
    {
        $this->assertSame(
            '{"repository":"https://[redacted]@github.com/acme/shop.git","branch":"main"}',
            CallRedactor::json(['repository' => 'https://deploy:ghp_secret@github.com/acme/shop.git', 'branch' => 'main']),
        );
        $this->assertSame('clone failed: git://[redacted]@git.example.com/x', CallRedactor::body('clone failed: git://u:p@git.example.com/x'));
        $this->assertSame('https://github.com/acme/shop.git', CallRedactor::text('https://github.com/acme/shop.git'));
    }

    public function test_query_parameters_follow_the_same_rule(): void
    {
        $this->assertSame('path=public_html%2Fa.php&token=%5Bredacted%5D', CallRedactor::query(['path' => 'public_html/a.php', 'token' => 't']));
    }

    public function test_binary_and_oversized_bodies_are_not_kept(): void
    {
        $this->assertSame('[binary body, 4 bytes]', CallRedactor::body("\x89PNG"));
        $this->assertSame('[body of 1048577 bytes, too large to keep]', CallRedactor::body('['.str_repeat(' ', CallRedactor::MAX_BODY_BYTES - 1).']'));
        $this->assertSame('<html>Bad Gateway</html>', CallRedactor::body('<html>Bad Gateway</html>'));
        $this->assertSame('', CallRedactor::body(''));
    }
}
