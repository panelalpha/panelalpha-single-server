<?php

namespace PanelAlpha\ClientArea\Contracts;

/**
 * The state of the panel's automatic SSL order for a project's domains: the `ssl_order_status` the Client Area shows
 * beside a domain and the project, and that keeps the SSL dialog from starting a second order while one runs.
 *
 * Community has no SSL orders: every domain is `none`
 * ({@see \PanelAlpha\ClientArea\Support\NoSslOrderStatuses}).
 */
interface SslOrderStatuses
{
    /**
     * `pending`, `in_progress`, `failed` or `none` per domain of the project, keyed by the domain as given.
     *
     * @param  list<string>  $domains
     * @return array<string, string>
     */
    public function forDomains(int $applicationId, array $domains): array;
}
