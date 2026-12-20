<?php

namespace PanelAlpha\EngineClient;

use PanelAlpha\EngineClient\Contracts\EngineTransport;

/**
 * Credentials and identity of one PanelAlpha Engine.
 *
 * $url is the Engine API base including the /api suffix,
 * e.g. https://engine.example.com:2011/api. $token is a Sanctum token minted on
 * the Engine with `pae api:token:create`.
 *
 * $caCertificate is a PEM the Engine (or its proxy) presents: when set,
 * EngineClient verifies against exactly that certificate; when null the system
 * CA store is used. TLS verification is never switched off.
 *
 * $timeout is the total HTTP timeout (seconds) the caller allows an ordinary
 * call to this Engine; null means EngineClient::DEFAULT_TIMEOUT_SECONDS. The
 * panel passes its own setting, so the client reads no panel config.
 *
 * $transport answers the calls instead of HTTP when the server is not an
 * Engine (a control-panel server of edition-multi); null for every Engine.
 *
 * $publicUrl is the Engine API under the server's public name, when $url
 * reaches it by an internal one; null when $url is already public.
 *
 * Single-engine editions bind one instance in the container with
 * id = DEFAULT_ID; Multi-server builds them from its `engines` table.
 */
final readonly class EngineConnection
{
    public const DEFAULT_ID = 1;

    public function __construct(
        public int $id,
        public string $url,
        public string $token,
        public ?string $caCertificate = null,
        public ?string $name = null,
        public ?int $timeout = null,
        public ?EngineTransport $transport = null,
        public ?string $publicUrl = null,
    ) {}

    /**
     * The server's public name or IP, which project domains point at.
     */
    public function publicHost(): ?string
    {
        $host = parse_url($this->publicUrl ?? $this->url, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? trim($host, '[]') : null;
    }
}
