<?php

namespace PanelAlpha\ClientArea\Http\Presenters;

use PanelAlpha\ClientArea\Contracts\SslOrderStatuses;
use PanelAlpha\ClientArea\Hosting\ProxiedDomains;
use PanelAlpha\ClientArea\Hosting\ServerAccountService;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * Shapes Engine domains the way the Client Area reads them (old
 * User\ServerAccount\DomainResource).
 *
 * The Engine DomainResource carries `details` (document_root, redirect_*,
 * force_https_redirect, aliases); the CA reads those keys at the top level and
 * expects `has_dns_zone`/`domain_zone`/`domain_ssl_details` placeholders (DNS
 * servers are disabled in single-server → no zones; SSL is fetched separately).
 */
final class DomainPresenter
{
    /**
     * @param  array<string, mixed>  $domain  Engine DomainResource
     * @param  string|null  $serverAccountId
     * @param  array<string, true>  $proxied  the project's proxied server names ({@see ProxiedDomains::of()})
     * @return array<string, mixed>
     */
    public function present(array $domain, ?string $serverAccountId = null, ?string $sslOrderStatus = null, array $proxied = []): array
    {
        $details = Payload::object($domain['details'] ?? null);
        $name = Payload::string($domain['domain'] ?? '');
        $sslOrderStatus ??= $serverAccountId === null || $name === ''
            ? 'none'
            : (app(SslOrderStatuses::class)->forDomains((int) $serverAccountId, [$name])[$name] ?? 'none');

        return [
            'id' => $domain['id'] ?? null,
            'domain' => $domain['domain'] ?? '',
            'type' => $domain['type'] ?? 'addon',
            'document_root' => $details['document_root'] ?? null,
            'redirect_enabled' => (bool) ($details['redirect_enabled'] ?? false),
            'redirect_url' => $details['redirect_url'] ?? null,
            'force_https_redirect' => (bool) ($details['force_https_redirect'] ?? false),
            // Added with `no_ssl`: the Engine serves it over plain HTTP only and gives it no certificate, so the SSL
            // column says "No SSL" instead of the fallback certificate a probe of port 443 meets.
            'ssl_disabled' => (bool) ($details['ssl_disabled'] ?? false),
            'aliases' => Payload::strings($details['aliases'] ?? null),
            'created_at' => $domain['created_at'] ?? null,
            'updated_at' => $domain['updated_at'] ?? null,
            // The panel's automatic SSL order for the domain.
            'ssl_order_status' => $sslOrderStatus,
            'server_account_id' => $serverAccountId,
            'domain_ssl_details' => null,
            'domain_zone' => null,
            'has_dns_zone' => false,
            'cdn_dns_records' => [],
            // Old `getCapabilities()` (CA HostingDomainsTable.vue:160,187,212).
            'capabilities' => $this->capabilities(Payload::string($domain['type'] ?? 'addon'), (bool) ($details['redirect_enabled'] ?? false), (bool) ($details['ssl_disabled'] ?? false), ProxiedDomains::proxies($domain, $proxied)),
        ];
    }

    /**
     * The old panel's per-type capability rules: primary only
     * for main/addon, SSL never for an alias, docroot/redirect for the four
     * known types – except a redirect of the main domain: it sends the
     * project's own URL away (a 301 on the canonical address), so the main
     * domain offers it only while one is still on, to switch it off
     * ({@see ServerAccountService::updateDomain()} refuses turning it on).
     * A domain with SSL turned off takes no certificate (the Engine refuses
     * one with `ssl_disabled`), so it offers no SSL edit. A domain proxied to
     * the project's app serves no files, so it offers no document root
     * ({@see ServerAccountService::updateDomain()} refuses a new one).
     *
     * @return array<string, bool>
     */
    private function capabilities(string $type, bool $redirectEnabled, bool $sslDisabled = false, bool $proxied = false): array
    {
        $known = in_array($type, ['main', 'addon', 'sub', 'alias'], true);

        return [
            'can_update_document_root' => $known && ! $proxied,
            'can_redirect' => $known && ($type !== 'main' || $redirectEnabled),
            'can_set_as_primary' => in_array($type, ['main', 'addon'], true),
            'can_manage_ssl' => $type !== 'alias' && ! $sslDisabled,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $domains
     * @param  array<string, true>  $proxied  the project's proxied server names ({@see ProxiedDomains::of()})
     * @return list<array<string, mixed>>
     */
    public function presentList(array $domains, ?string $serverAccountId = null, array $proxied = []): array
    {
        // One look at the orders for the whole list.
        $names = array_values(array_filter(array_map(static fn (array $d): string => Payload::string($d['domain'] ?? ''), $domains), static fn (string $name): bool => $name !== ''));
        $statuses = $serverAccountId === null ? [] : app(SslOrderStatuses::class)->forDomains((int) $serverAccountId, $names);

        return array_map(fn (array $d) => $this->present($d, $serverAccountId, $statuses[Payload::string($d['domain'] ?? '')] ?? 'none', $proxied), $domains);
    }
}
