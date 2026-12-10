#!/usr/bin/env bash
# Fails when a workflow names a GitHub-hosted runner label, also as a `||` fallback
# behind a runner variable (2026-12-10: no GitHub-hosted jobs).
# Usage: no-hosted-runners.sh [workflows-dir] [allowlist]
# Allowlist lines are `<workflow file>:<job id>  # why`. An entry that matches nothing fails too.
set -euo pipefail
dir="${1:-.github/workflows}"
allow="${2:-.github/hosted-runners-allowlist.txt}"
shopt -s nullglob
files=("$dir"/*.yml "$dir"/*.yaml)
[ "${#files[@]}" -gt 0 ] || { echo "no workflow files in $dir" >&2; exit 2; }

hits="$(awk '
  FNR == 1 { job = "-"; in_jobs = 0; n = split(FILENAME, p, "/"); file = p[n] }
  { sub(/\r$/, "") }
  /^jobs:/ { in_jobs = 1; next }
  /^[A-Za-z]/ { in_jobs = 0 }
  in_jobs && /^  [A-Za-z0-9_-]+:[ \t]*(#.*)?$/ { job = $1; sub(/:.*/, "", job) }
  /^[ \t]*#/ { next }
  /^[ \t]*description:/ { next }
  { sub(/[ \t]#.*$/, "") }
  /(^|[^A-Za-z0-9_:.\/-])(ubuntu-(latest|slim|[0-9][0-9]\.[0-9][0-9])|windows-(latest|20[0-9][0-9])|macos-(latest|[0-9][0-9]))($|[^A-Za-z0-9.])/ {
    print file ":" job " line " FNR ": " $0
  }
' "${files[@]}")"

allowed=""
[ -f "$allow" ] && allowed="$(sed -e 's/#.*//' -e 's/[[:space:]]*$//' -e '/^$/d' "$allow")"

bad=0
while IFS= read -r hit; do
  [ -n "$hit" ] || continue
  key="${hit%% line *}"
  grep -qxF -- "$key" <<<"$allowed" || { echo "GitHub-hosted runner: $hit"; bad=1; }
done <<<"$hits"

while IFS= read -r key; do
  [ -n "$key" ] || continue
  grep -qF -- "$key line " <<<"$hits" || { echo "stale allowlist entry, delete it: $key"; bad=1; }
done <<<"$allowed"

if [ "$bad" = 0 ]; then echo "no GitHub-hosted runners outside the allowlist"; fi
exit "$bad"
