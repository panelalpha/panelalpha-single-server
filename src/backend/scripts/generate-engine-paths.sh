#!/usr/bin/env bash
#
# Regenerates tests/Feature/Docs/engine-paths.txt, the committed list of Engine
# source paths and their line counts the citation guard checks
# `// Engine: <path>:<line>` against.
#
# The committed list is the Engine 2.5.0 the panel ships with, and nothing
# else: `origin/develop-2-5-0` at `9fa6cc8919`. A file that
# release no longer has is not in the list and a line past the end of a file is
# not a line, so a citation written against older Engine code fails the guard
# until it names the code as it is now. Regenerate it with
#
#   ENGINE_BRANCHES="origin/develop-2-5-0" scripts/generate-engine-paths.sh
#
# whenever that branch moves, fix the citations the guard then reports, and
# commit both.
#
# Two files of the site IP access feature are added by hand until it is in that
# branch (engine `feat/site-protection-ip-access`): ProjectIpAccessController.php
# and System/Project/SiteIpAccess.php. Regenerating drops them; add them back
# until the branch is merged.
#
# So is System/Project/FileLogins.php (a project's FTP and SFTP logins off and
# on, Engine 2.5.1), until that is in the committed branch.
#
# The script can still union several refs (ENGINE_BRANCHES, space-separated; a
# path on several keeps the largest line count): its default names the three
# refs the list was first built from. Use one ref for the committed list.
#
# The format is one `core/<path>\t<lineCount>` per line, so a citation can be
# validated against both the path and the line it names.
#
# The Engine repo is read-only reference and is not part of this checkout, so the
# path is configurable. Override the refs with ENGINE_BRANCHES (space-separated)
# or ENGINE_BRANCH (single):
#
#   ENGINE_REPO=/path/to/engine ENGINE_BRANCHES="gitlab-develop-29ae50bc0 origin/GITHUB/develop origin/feat/wordpress" \
#     scripts/generate-engine-paths.sh
#
set -euo pipefail

engine_repo="${ENGINE_REPO:-/home/miodek/projects/engine}"
branches="${ENGINE_BRANCHES:-${ENGINE_BRANCH:-gitlab-develop-29ae50bc0 origin/GITHUB/develop origin/feat/wordpress}}"
out="$(cd "$(dirname "$0")/.." && pwd)/tests/Feature/Docs/engine-paths.txt"

# `git grep -c ''` prints `branch:path:count` for every text file; strip the
# branch prefix and turn the trailing `:count` into a tab. Only the three
# Engine roots a citation may name are emitted.
tmp="$(mktemp)"
trap 'rm -f "$tmp"' EXIT
: > "$tmp"
for branch in $branches; do
  git -C "$engine_repo" grep -c '' "$branch" -- core/app core/config core/database \
    | sed -E "s|^${branch//./\\.}:||" \
    | sed -E 's|:([0-9]+)$|\t\1|' >> "$tmp"
done

# Dedupe by path, keeping the largest line count, so a path present on both refs
# is not ambiguous.
awk -F'\t' 'NF==2 { if (!($1 in c) || $2+0 > c[$1]) c[$1]=$2+0 } END { for (p in c) print p"\t"c[p] }' "$tmp" \
  | LC_ALL=C sort > "$out"

echo "wrote $(wc -l < "$out") Engine paths with line counts from $branches to $out"
