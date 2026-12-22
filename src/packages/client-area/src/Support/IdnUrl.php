<?php

namespace PanelAlpha\ClientArea\Support;

/**
 * An address with its host in punycode, as a browser opens it: DNS, the
 * host guard and the Engine take ASCII names only, so `https://bücher.de/`
 * would be reported unreachable. Converted non-transitionally, as browsers
 * resolve `ß` and `ς`.
 */
final class IdnUrl
{
    public static function toAscii(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }
        $host = parse_url($value, PHP_URL_HOST);
        if (! is_string($host) || preg_match('/[^\x00-\x7F]/', $host) !== 1) {
            return $value;
        }
        $ascii = idn_to_ascii($host, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
        if ($ascii === false) {
            return $value;
        }

        return self::replaceHost($value, $host, $ascii);
    }

    /** The host follows the scheme and any userinfo, so the first match after them is the host itself. */
    private static function replaceHost(string $value, string $host, string $ascii): string
    {
        $start = strpos($value, '//');
        if ($start === false) {
            return $value;
        }
        $authorityEnd = strcspn($value, '/?#', $start + 2) + $start + 2;
        $at = strrpos(substr($value, 0, $authorityEnd), '@');
        $offset = strpos($value, $host, $at === false ? $start + 2 : $at + 1);
        if ($offset === false) {
            return $value;
        }

        return substr_replace($value, $ascii, $offset, strlen($host));
    }
}
