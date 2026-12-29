#!/bin/sh
# Usage: fetch-languages <target dir> "<locale> <locale> ..."
# Downloads WordPress core language packs for the version in composer.lock.
set -eu

target="$1"
locales="$2"
mkdir -p "$target"

version="$(php -r '
    foreach (json_decode(file_get_contents("composer.lock"), true)["packages"] as $p) {
        if ($p["name"] === "roots/wordpress") { echo $p["version"]; }
    }')"

for locale in $locales; do
    url="$(curl -fsSL --retry 3 "https://api.wordpress.org/translations/core/1.0/?version=${version}" \
        | LOCALE="$locale" php -r '
            foreach (json_decode(stream_get_contents(STDIN), true)["translations"] ?? [] as $t) {
                if ($t["language"] === getenv("LOCALE")) { echo $t["package"]; }
            }' || true)"

    case "$url" in
        https://downloads.wordpress.org/translation/core/*.zip) ;;
        *) echo "WARNING: no language pack for ${locale} (WordPress ${version}), skipping" >&2; continue ;;
    esac

    work="$(mktemp -d)"
    if curl -fsSL --retry 3 -o "$work/pack.zip" "$url" && unzip -q "$work/pack.zip" '*.mo' '*.json' -d "$work/out"; then
        find "$work/out" -type f \( -name '*.mo' -o -name '*.json' \) -exec cp {} "$target/" \;
        echo "Installed ${locale} from ${url}"
    else
        echo "WARNING: cannot download the ${locale} language pack, skipping" >&2
    fi
    rm -rf "$work"
done
