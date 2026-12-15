<?php

namespace PanelAlpha\Community\Hub;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use PanelAlpha\EngineClient\Support\Payload;
use Throwable;

/**
 * A connect request the browser started and has not finished, kept encrypted
 * in the visitor's own session: device_code never reaches the browser.
 */
final readonly class PendingHubConnect
{
    private const string SESSION_KEY = 'community.hub_connect';

    public function __construct(
        public string $deviceCode,
        public string $state,
        public ?string $adminUrl,
        public ?string $serverName,
        public int $expiresAt,
    ) {}

    /** The request kept in this session; null when there is none or it cannot be read. */
    public static function of(Request $request): ?self
    {
        $value = $request->hasSession() ? $request->session()->get(self::SESSION_KEY) : null;
        if (! is_string($value) || $value === '') {
            return null;
        }
        try {
            $data = Payload::object(json_decode(Crypt::decryptString($value), true));
        } catch (Throwable) {
            return null;
        }

        return new self(
            Payload::string($data['device_code'] ?? null),
            Payload::string($data['state'] ?? null),
            Payload::nullableString($data['admin_url'] ?? null),
            Payload::nullableString($data['server_name'] ?? null),
            Payload::int($data['expires_at'] ?? null) ?? 0,
        );
    }

    public static function forget(Request $request): void
    {
        if ($request->hasSession()) {
            $request->session()->forget(self::SESSION_KEY);
        }
    }

    public function keep(Request $request): void
    {
        $request->session()->put(self::SESSION_KEY, Crypt::encryptString(json_encode([
            'device_code' => $this->deviceCode,
            'state' => $this->state,
            'admin_url' => $this->adminUrl,
            'server_name' => $this->serverName,
            'expires_at' => $this->expiresAt,
        ], JSON_THROW_ON_ERROR)));
    }

    public function expired(): bool
    {
        return $this->expiresAt < now()->getTimestamp();
    }
}
