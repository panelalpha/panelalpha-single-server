<?php

namespace App\Http\Middleware;

use App\Support\VisitorHost;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use PanelAlpha\ClientArea\Contracts\PanelUrl;
use PanelAlpha\ClientArea\Support\Payload;
use Symfony\Component\HttpFoundation\Response;

/**
 * Let a browser on the panel's own address keep its Sanctum session: the
 * `host[:port]` of the saved panel URL and of `APP_URL` are added to
 * `sanctum.stateful` for this request (before `statefulApi()`).
 *
 * `APP_URL` is needed because the image's `SANCTUM_STATEFUL_DOMAINS` replaces
 * Sanctum's default list and a fresh install has no saved URL until setup ends.
 *
 * The request's own address is stateful too when `Origin` (else `Referer`)
 * names it, for a panel reached on another address than `APP_URL` (e.g. a
 * NAT'd host). A request from another site never matches.
 */
final class AddPanelUrlToStatefulDomains
{
    public function __construct(private readonly PanelUrl $panelUrl) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        try {
            $stored = $this->panelUrl->stored();
        } catch (QueryException) {
            // No settings table yet (a fresh checkout before the migration):
            // nothing is stored, so only APP_URL is left.
            $stored = null;
        }

        $stateful = Payload::strings(config('sanctum.stateful'));
        foreach ([$stored, config('app.url')] as $url) {
            $entry = is_string($url) ? $this->statefulEntry($url) : null;
            if ($entry !== null && ! in_array($entry, $stateful, true)) {
                $stateful[] = $entry;
            }
        }
        $own = $this->sameOriginHost($request);
        if ($own !== null && ! in_array($own, $stateful, true)) {
            $stateful[] = $own;
        }
        config(['sanctum.stateful' => $stateful]);

        return $next($request);
    }

    /**
     * The request's own `host[:port]` when its `Origin` (else `Referer`) names
     * that same host and port, or null.
     */
    private function sameOriginHost(Request $request): ?string
    {
        $from = $request->headers->get('origin');
        if ($from === null || $from === '' || $from === 'null') {
            $from = $request->headers->get('referer');
        }
        if ($from === null || $from === '') {
            return null;
        }

        $entry = $this->statefulEntry($from);
        if ($entry === null) {
            return null;
        }
        $entry = strtolower($entry);

        // The address with the port the visitor used (VisitorHost): the Admin
        // Area on `:8443` reaches the app as the bare host.
        foreach ([strtolower($request->getHttpHost()), VisitorHost::of($request)] as $own) {
            if ($entry === $own) {
                return $own;
            }
        }

        return null;
    }

    /**
     * The `host[:port]` Sanctum compares, or null for a URL without a host.
     */
    private function statefulEntry(string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            return null;
        }
        $port = parse_url($url, PHP_URL_PORT);

        return is_int($port) ? $host.':'.$port : $host;
    }
}
