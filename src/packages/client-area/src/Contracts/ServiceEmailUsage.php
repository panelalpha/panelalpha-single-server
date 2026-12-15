<?php

namespace PanelAlpha\ClientArea\Contracts;

use PanelAlpha\ClientArea\Services\HostingService;

/**
 * The e-mail part of a project's usage, read from its service's e-mail server
 * (old `ServerAccountController::usage()` and `AbstractEmailServer::usage()`).
 * Community has no e-mail servers, so its answer is always null.
 */
interface ServiceEmailUsage
{
    /**
     * Null when the service has no e-mail server. Otherwise the server's
     * metrics (`email_accounts`, `forwarders`, `email_storage` in bytes), each
     * `{usage, maximum}` with a null maximum for unlimited; an empty array when
     * the server could not be read.
     *
     * @return array<string, array{usage: int|null, maximum: int|null}>|null
     */
    public function usage(HostingService $service): ?array;
}
