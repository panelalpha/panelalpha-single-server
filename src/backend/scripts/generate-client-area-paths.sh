#!/usr/bin/env bash
#
# Regenerates tests/Feature/Docs/client-area-paths.txt, the committed list of
# Client Area source paths and their line counts the CA citation guard checks
# `// CA: <path>:<line>` and `// CA reads: <path>:<line>` against. Run it
# whenever base moves its `src/frontend/client-area` pin; commit the result.
#
# The list is read from the Client Area we ship: the panel/frontend/client-area
# commit this checkout pins at `src/frontend/client-area`, read from git (the
# working tree of the submodule may be anywhere, or not checked out). By default
# the repository is the submodule itself; another clone that has the pinned
# commit works too, and CLIENT_AREA_REF reads another commit:
#
#   CLIENT_AREA_REPO=/path/to/client-area scripts/generate-client-area-paths.sh
#   CLIENT_AREA_REF=origin/develop scripts/generate-client-area-paths.sh
#
# The format is one `src/frontend/client-area/src/<path>\t<lineCount>` per line,
# the path from base's root. Only the Client Area's `src/` is listed, without
# its unit tests and their helpers (`*.test.ts`, `*.test-kit.ts`,
# `*.fixtures.ts`, `*.spec.ts`, `src/test/`) and binary files. A citation names
# either that full path or the path from the Client Area root (`src/...`); see
# CACitationScanner::clientPathIndex().
set -euo pipefail

backend="$(cd "$(dirname "$0")/.." && pwd)"
base_root="$(cd "$backend/../.." && pwd)"
out="$backend/tests/Feature/Docs/client-area-paths.txt"
prefix='src/frontend/client-area/'

client_repo="${CLIENT_AREA_REPO:-$base_root/src/frontend/client-area}"
ref="${CLIENT_AREA_REF:-$(git -C "$base_root" rev-parse HEAD:src/frontend/client-area)}"

git -C "$client_repo" cat-file -e "$ref^{commit}" 2>/dev/null || {
  echo "$client_repo has no commit $ref (git submodule update --init src/frontend/client-area, or fetch it)" >&2
  exit 1
}
sha="$(git -C "$client_repo" rev-parse "$ref^{commit}")"

# `git grep -I -c ''` prints `<sha>:path:count` for every text file; strip the
# `<sha>:` prefix, drop the unit tests, turn the trailing `:count` into a tab and
# prefix the path of the submodule in base.
git -C "$client_repo" grep -I -c '' "$sha" -- src \
  | sed -E "s|^$sha:||" \
  | grep -Ev '(\.test\.ts|\.test-kit\.ts|\.spec\.ts|\.fixtures\.ts|^src/test/)' \
  | sed -E "s|^([^\t]+):([0-9]+)\$|$prefix\1\t\2|" \
  | LC_ALL=C sort > "$out"

echo "wrote $(wc -l < "$out") Client Area paths of ${sha:0:8} with line counts to $out"
