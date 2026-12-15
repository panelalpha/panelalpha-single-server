<?php

namespace PanelAlpha\ClientArea\Support;

/**
 * A domain's redirect target as the old Client Area sent it: the edit form
 * gave an address typed without a scheme `https://`, and a field left at the
 * bare `https://` it pre-filled counted as empty
 * (`DomainsActionsMixin.js` `normalizeRedirectUrlProtocol`). The panel does it
 * for every caller, so an API key or the Admin Area may send `example.com`.
 */
final class RedirectUrl
{
    public static function normalize(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        $url = trim($value);
        if ($url === '' || preg_match('#^https?://$#i', $url) === 1) {
            return null;
        }
        // Any other scheme is left to the request's rules, which refuse what
        // the Engine would not redirect to. A scheme needs no `//` (`mailto:`,
        // `javascript:`): given `https://` such a value redirected to the host
        // after its `@`. A host and port (`example.com:8080`) has none.
        if (preg_match('#^[a-z][a-z0-9+.-]*:(?!\d+(?:[/?\#]|$))#i', $url) !== 1) {
            return 'https://'.$url;
        }

        return $url;
    }
}
