#!/usr/bin/env bash
#
# The panel signs a user in and changes account and project state (delete a
# project, change the e-mail address), so no other site may frame it
# (clickjacking) and no browser may second-guess a response's content type.
# Every response of the front server carries the set: the HTML, the static
# assets, the `/api` answers and nginx's own error pages (hence `always`). The
# `/ws` upgrade is a tunnel, not a page: it keeps its handshake answer as the
# upstream writes it (config/nginx.conf opts its location out).
#
# HSTS only when the panel's own URL is https and names a host, and only on
# answers to that host. The Engine's front nginx terminates TLS and talks plain
# http to this container, so the request scheme here says nothing about the
# visitor's; APP_URL is the same fact write-https-redirect.sh keys the
# http->https redirect on, and an install served over http on purpose must not
# pin https in a browser. An IP address is left out: its certificate is
# self-signed and browsers ignore HSTS for an IP anyway (RFC 6797 8.1). Any
# other name that reaches the container (a test address, a name the operator
# has not given a certificate yet) is not pinned either. No includeSubDomains:
# the panel may share its parent domain with other services.
#
# Two files are generated:
# - snippets/panelalpha-security-headers.conf, included by config/nginx.conf in
#   the front server **and** in every location that sets its own `add_header`
#   (a location with one drops the server's whole set);
# - snippets/panelalpha-hsts-map.conf, included in the http block: the map from
#   $host to the HSTS value. An empty value makes add_header send nothing, and
#   the map keeps `if` out of the locations (an `if` there drops try_files).
#
# $1 is the filesystem root the config is written under (default /), so a test
# can run this fragment against a temp root. APP_URL is the
# panel's public origin (panelalpha.yaml `APP_URL: '${PA_PUBLIC_URL}'`). The
# decision goes to stdout ("hsts <host>" or "no hsts (<reason>)") for the
# entrypoint's log.
set -euo pipefail

ROOT="${1:-}"
TARGET="$ROOT/etc/nginx/snippets/panelalpha-security-headers.conf"
MAP="$ROOT/etc/nginx/snippets/panelalpha-hsts-map.conf"

# A .env value may arrive quoted either way.
URL="${APP_URL:-}"
URL="${URL#"${URL%%[![:space:]]*}"}"
URL="${URL%"${URL##*[![:space:]]}"}"
URL="${URL#[\"\']}"
URL="${URL%[\"\']}"
URL="${URL,,}"

HOST=""
REASON=""
if [[ "$URL" != https://* ]]; then
    REASON="APP_URL is not https"
else
    authority="${URL#https://}"
    authority="${authority%%[/?#]*}"
    authority="${authority##*@}"
    if [[ "$authority" == \[* ]]; then
        REASON="APP_URL is an IP address"
    else
        host="${authority%%:*}"
        host="${host%.}"
        if [[ -z "$host" ]]; then
            REASON="APP_URL has no host"
        elif [[ "$host" =~ ^[0-9]+(\.[0-9]+){3}$ ]]; then
            REASON="APP_URL is an IP address"
        elif [[ ! "$host" =~ ^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*$ ]]; then
            REASON="APP_URL has no valid host name"
        else
            HOST="$host"
        fi
    fi
fi

mkdir -p "$ROOT/etc/nginx/snippets"

{
    printf '# Generated at container start by backend/scripts/write-security-headers.sh.\n'
    printf '# Included by the front server and by every location that sets its own add_header.\n'
    printf 'add_header X-Frame-Options "DENY" always;\n'
    printf 'add_header X-Content-Type-Options "nosniff" always;\n'
    printf 'add_header Referrer-Policy "strict-origin-when-cross-origin" always;\n'
    if [[ -n "$HOST" ]]; then
        printf '# APP_URL is https: the browser may only reach the panel over https\n'
        printf '# (only on answers to its host, see panelalpha-hsts-map.conf).\n'
        printf 'add_header Strict-Transport-Security $panelalpha_hsts always;\n'
    else
        printf '# %s: no HSTS.\n' "$REASON"
    fi
} > "$TARGET"

{
    printf '# Generated at container start by backend/scripts/write-security-headers.sh.\n'
    printf '# The HSTS value per visited host; empty means no header.\n'
    printf 'map $host $panelalpha_hsts {\n'
    printf '    default "";\n'
    if [[ -n "$HOST" ]]; then
        printf '    "%s" "max-age=31536000";\n' "$HOST"
    fi
    printf '}\n'
} > "$MAP"

if [[ -n "$HOST" ]]; then
    printf 'hsts %s\n' "$HOST"
else
    printf 'no hsts (%s)\n' "$REASON"
fi
