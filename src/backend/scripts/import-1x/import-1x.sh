#!/usr/bin/env bash
# PanelAlpha 1.9.x -> this panel: load an export made by export-1x.sh into a running panel.
#
#   bash import-1x.sh <export.tar.gz> --project <name>     the panel is an Engine project (run on the Engine host)
#   bash import-1x.sh <export.tar.gz> --container <name>   the panel is a standalone Docker container
#   bash import-1x.sh <export.tar.gz> --backend <dir>      the panel is installed by hand (its src/backend)
#
# Anything after `--` goes to `php artisan panel:import-1x` (--engine=<old id>=<engine id>, --dry-run, --force).
# The export is copied into the panel's data volume, imported, and removed again: it holds secrets.
set -euo pipefail

say() { printf '>>> %s\n' "$*"; }
die() { printf '[ERROR] %s\n' "$*" >&2; exit 1; }

ARCHIVE=${1:-}
[ -n "$ARCHIVE" ] && [ -f "$ARCHIVE" ] || die "usage: $0 <export.tar.gz> --project <name> | --container <name> | --backend <dir> [-- import options]"
shift
MODE=''
TARGET=''
while [ $# -gt 0 ]; do
    case "$1" in
    --project | --container | --backend) MODE=${1#--}; TARGET=${2:-}; shift 2 ;;
    --) shift; break ;;
    *) die "unknown option $1" ;;
    esac
done
[ -n "$MODE" ] && [ -n "$TARGET" ] || die "name where the panel runs: --project, --container or --backend"
IN_PANEL=/app/data/import-1x.tar.gz
PANEL_CONTAINER=panelalpha-single-server

case "$MODE" in
project)
    [ "$(id -u)" = 0 ] || die "run as root on the Engine host"
    docker inspect "$TARGET" >/dev/null 2>&1 || die "no Engine project container '$TARGET' on this host"
    say "Copying the export into project $TARGET"
    # Streamed, not `docker cp`: a project container's bind mounts make docker cp into it fail.
    docker exec -i "$TARGET" docker exec -i "$PANEL_CONTAINER" sh -c "umask 077 && cat > $IN_PANEL" < "$ARCHIVE"
    run() { docker exec "$TARGET" docker exec -u www-data -w /app/backend "$PANEL_CONTAINER" "$@"; }
    root() { docker exec "$TARGET" docker exec "$PANEL_CONTAINER" "$@"; }
    ;;
container)
    docker inspect "$TARGET" >/dev/null 2>&1 || die "no container '$TARGET'"
    say "Copying the export into container $TARGET"
    docker exec -i "$TARGET" sh -c "umask 077 && cat > $IN_PANEL" < "$ARCHIVE"
    run() { docker exec -u www-data -w /app/backend "$TARGET" "$@"; }
    root() { docker exec "$TARGET" "$@"; }
    ;;
backend)
    [ -f "$TARGET/artisan" ] || die "no artisan in $TARGET"
    IN_PANEL=$(mktemp -d)/import-1x.tar.gz
    cp "$ARCHIVE" "$IN_PANEL"
    run() { (cd "$TARGET" && "$@"); }
    root() { "$@"; }
    ;;
esac

root chown www-data:www-data "$IN_PANEL" 2>/dev/null || true
root chmod 600 "$IN_PANEL"
status=0
run php artisan panel:import-1x "$IN_PANEL" "$@" || status=$?
root rm -f "$IN_PANEL"
[ "$status" = 0 ] || die "the import failed; nothing was changed (see the message above)"
