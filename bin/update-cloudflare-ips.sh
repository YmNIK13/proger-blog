#!/usr/bin/env bash
# Refreshes the Cloudflare ranges in docker/nginx/client-ip.conf.
set -euo pipefail
cd "$(dirname "$0")/.."

file=docker/nginx/client-ip.conf
ranges="$( { curl -fsS https://www.cloudflare.com/ips-v4; echo; curl -fsS https://www.cloudflare.com/ips-v6; echo; } | grep .)"
if grep -qvE '^[0-9a-fA-F.:]+/[0-9]{1,3}$' <<<"$ranges" || [ "$(wc -l <<<"$ranges")" -lt 10 ]; then
    echo "Unexpected response from cloudflare.com, nothing changed" >&2
    exit 1
fi

tmp="$(mktemp)"
trap 'rm -f "$tmp"' EXIT
RANGES="$ranges" awk '
    /# BEGIN cloudflare/ { print; n = split(ENVIRON["RANGES"], r, "\n"); for (i = 1; i <= n; i++) print "    " r[i] " 1;"; skip = 1; next }
    /# END cloudflare/   { skip = 0 }
    !skip
' "$file" > "$tmp"
cat "$tmp" > "$file"
git --no-pager diff --stat -- "$file"
