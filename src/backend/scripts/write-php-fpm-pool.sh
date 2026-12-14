#!/usr/bin/env bash
#
# The size of php-fpm's default `www` pool, from PHP_FPM_MAX_CHILDREN: the most
# web requests the panel serves at once. A pool fragment is written that
# php-fpm reads after www.conf; a later `[www]` section overrides the same keys
# of the pool.
#
# Unset (the default), the pool is sized from the memory the container may use:
# one worker per 64 MB, at least 5 (the image's own www.conf) and at most 40
# (the 1.x default). The image default alone (5 workers) queues concurrent
# project reads long enough to time the Admin Area out. PHP_FPM_MEMORY_MB overrides the memory read from
# the cgroup limit or /proc/meminfo (tests set it).
#
# The spare-server settings must fit inside the limit, or php-fpm refuses to
# start: they keep www.conf's values (start 2, spare 1 to 3) and shrink with a
# limit below 3. A value that is not a whole number from 1 to 1024 is ignored
# with a warning and the pool is sized from memory (the container still starts).
#
# The fragment goes into the pool directory of the PHP php-fpm runs: the
# CLI's version, which the image installs with php-fpm (both the source build
# and the paid images run 8.4). A hard-coded 8.5 once left the paid images' pool at
# 5 workers (pitest22-25 N1). PHP_FPM_VERSION overrides it (tests).
#
# $1 is the filesystem root the config is written under (default /), so a test
# can run this fragment against a temp root.
set -euo pipefail

ROOT="${1:-}"
PHP_VERSION="${PHP_FPM_VERSION:-$(php -r 'echo PHP_MAJOR_VERSION, ".", PHP_MINOR_VERSION;' 2>/dev/null || true)}"
if ! [[ "$PHP_VERSION" =~ ^[0-9]+\.[0-9]+$ ]]; then
    printf '[bootstrap] php-fpm pool not sized: the PHP version could not be read (%s)\n' "$PHP_VERSION" >&2
    echo "the image default"

    exit 0
fi
TARGET="$ROOT/etc/php/$PHP_VERSION/fpm/pool.d/zz-panelalpha-www.conf"
LIMIT="${PHP_FPM_MAX_CHILDREN:-}"
LIMIT="${LIMIT//[[:space:]]/}"
MIN_AUTO=5
MAX_AUTO=40
MB_PER_WORKER=64

mkdir -p "$(dirname "$TARGET")"

# The memory this container may use, in MB: the cgroup limit when there is
# one, else the machine's memory.
memory_mb() {
    local mb="${PHP_FPM_MEMORY_MB:-}" limit total
    if [[ "$mb" =~ ^[0-9]{1,9}$ ]]; then
        echo $(( 10#$mb ))
        return
    fi
    total=$(awk '/^MemTotal:/ {print int($2 / 1024)}' /proc/meminfo 2>/dev/null || true)
    for file in /sys/fs/cgroup/memory.max /sys/fs/cgroup/memory/memory.limit_in_bytes; do
        limit=$(cat "$file" 2>/dev/null || true)
        if [[ "$limit" =~ ^[0-9]+$ ]]; then
            limit=$(( limit / 1048576 ))
            if [[ -z "$total" ]] || (( limit < total )); then
                total=$limit
            fi
            break
        fi
    done
    echo "${total:-0}"
}

SOURCE="PHP_FPM_MAX_CHILDREN"
if [[ -n "$LIMIT" ]] && ! [[ "$LIMIT" =~ ^[0-9]{1,4}$ && 10#$LIMIT -ge 1 && 10#$LIMIT -le 1024 ]]; then
    printf '[bootstrap] ignoring PHP_FPM_MAX_CHILDREN: not a whole number from 1 to 1024: %s\n' "$LIMIT" >&2
    LIMIT=""
fi
if [[ -z "$LIMIT" ]]; then
    MEMORY=$(memory_mb)
    LIMIT=$(( MEMORY / MB_PER_WORKER ))
    (( LIMIT < MIN_AUTO )) && LIMIT=$MIN_AUTO
    (( LIMIT > MAX_AUTO )) && LIMIT=$MAX_AUTO
    SOURCE="sized from ${MEMORY} MB (one worker per ${MB_PER_WORKER} MB, ${MIN_AUTO} to ${MAX_AUTO})"
fi

LIMIT=$(( 10#$LIMIT ))
MAX_SPARE=$(( LIMIT < 3 ? LIMIT : 3 ))
START=$(( LIMIT < 2 ? LIMIT : 2 ))

cat > "$TARGET" <<CONF
; Generated at container start by backend/scripts/write-php-fpm-pool.sh.
; PHP_FPM_MAX_CHILDREN: the most web requests the www pool serves at once.
; ${SOURCE}
[www]
pm = dynamic
pm.max_children = ${LIMIT}
pm.start_servers = ${START}
pm.min_spare_servers = 1
pm.max_spare_servers = ${MAX_SPARE}
CONF
echo "$LIMIT"
