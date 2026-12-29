#!/usr/bin/env bash
# "composer audit" knows nothing about WordPress core or wordpress.org plugins:
# it reported no issue for the vulnerable 6.9.4. This asks wordpress.org.
# Exit 1: core is marked insecure, or a plugin was withdrawn. Outdated = warning.
set -euo pipefail
cd "$(dirname "$0")/.."

fail=0
warn() { echo "${GITHUB_ACTIONS:+::warning::}$*"; }
error() { echo "${GITHUB_ACTIONS:+::error::}$*"; fail=1; }

core="$(jq -r '.packages[] | select(.name == "roots/wordpress") | .version' composer.lock)"
state="$(curl -fsS --retry 3 https://api.wordpress.org/core/stable-check/1.0/ | jq -r --arg v "$core" '.[$v] // "unknown"')"
case "$state" in
    latest)   echo "WordPress $core: latest" ;;
    outdated) warn "WordPress $core: outdated, a newer release exists" ;;
    *)        error "WordPress $core: $state" ;;
esac

while read -r name version; do
    slug="${name#wp-plugin/}"
    info="$(curl -sS --retry 3 "https://api.wordpress.org/plugins/info/1.0/${slug}.json")"
    latest="$(jq -r '.version // empty' <<<"$info")"
    if [ -z "$latest" ] || [ "$(jq -r '.closed // false' <<<"$info")" = "true" ]; then
        error "Plugin $slug: not available on wordpress.org (closed or removed)"
    elif [ "$latest" != "$version" ]; then
        warn "Plugin $slug: $version installed, $latest available"
    else
        echo "Plugin $slug $version: latest"
    fi
done < <(jq -r '.packages[] | select(.name | startswith("wp-plugin/")) | "\(.name) \(.version)"' composer.lock)

exit "$fail"
