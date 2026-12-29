#!/usr/bin/env bash
# Black-box security and availability checks. Sends only harmless requests.
#
#   bin/smoke-test.sh http://localhost:10302                  local stack
#   bin/smoke-test.sh https://proger.click                    after deployment
#   bin/smoke-test.sh http://127.0.0.1:10301 proger.click     on the server, before Caddy is switched on
#
# TEST_RATE_LIMIT=1 also checks the login limit (blocks logins from your address
# for about a minute).
set -uo pipefail

base="${1:?usage: bin/smoke-test.sh <base URL> [Host header]}"
base="${base%/}"
curl_args=(-sS --max-time 20 --path-as-is)
[ -z "${2:-}" ] || curl_args+=(-H "Host: $2" -H 'X-Forwarded-Proto: https')
passed=0
failed=0

check() { # description, regex, actual
    if [[ "$3" =~ ^($2)$ ]]; then
        passed=$((passed + 1)); echo "ok    $1 ($3)"
    else
        failed=$((failed + 1)); echo "FAIL  $1: expected $2, got ${3:-nothing}"
    fi
}
code() { curl "${curl_args[@]}" -o /dev/null -w '%{http_code}' "$@" 2>/dev/null; }

echo "== Pages"
check "home page" 200 "$(code "$base/")"
check "search" 200 "$(code "$base/?s=test")"
check "unknown page" 404 "$(code "$base/no-such-page-$RANDOM/")"
check "feed" 200 "$(code "$base/feed/")"
check "robots.txt" 200 "$(code "$base/robots.txt")"
check "public REST API" 200 "$(code "$base/wp-json/wp/v2/posts")"
check "login page" 200 "$(code "$base/wp/wp-login.php")"
check "theme stylesheet" 200 "$(code "$base/app/themes/proger-blog/build/main.css")"
check "self-hosted Prism" 200 "$(code "$base/app/themes/proger-blog/build/vendor/prism/prism.min.js")"

echo "== Page cache"
article="$(curl "${curl_args[@]}" "$base/wp-json/wp/v2/posts?per_page=1&_fields=link" 2>/dev/null | tr -d '\\' | sed -nE 's#.*"link":"https?://[^/]+(/[^"]*)".*#\1#p')"
if [ -n "$article" ]; then
    code "$base$article" >/dev/null
    hit="$(curl "${curl_args[@]}" -D - -o /dev/null "$base$article" | grep -ciE '^x-wp-super-cache: served')"
    check "article is served from cache" 1 "$hit"
else
    echo "skip  no published articles"
fi

echo "== Files that must not be served"
for path in /.env /.env.local /.git/config /.git/HEAD /composer.json /composer.lock /wp-cli.yml /wp-config.php \
    /config/application.php /vendor/autoload.php /integrity.sha256 /backup.sql /dump.sql.gz /debug.log /app/debug.log \
    /wp/wp-config.php /wp/wp-config-sample.php /wp/readme.html /wp/license.txt /wp/wp-settings.php \
    /wp/wp-includes/version.php /wp/wp-admin/includes/file.php /wp/wp-admin/install.php /wp/wp-admin/setup-config.php \
    /wp/xmlrpc.php /xmlrpc.php /wp/wp-signup.php /wp/wp-trackback.php /wp/wp-mail.php /wp/wp-comments-post.php \
    /app/wp-cache-config.php /app/advanced-cache.php /app/mu-plugins/proger-security.php \
    /app/themes/proger-blog/functions.php /app/themes/proger-blog/package.json /app/themes/proger-blog/src/styles/main.css.map \
    /app/plugins/wordpress-seo/wp-seo.php /app/plugins/wordpress-seo/readme.txt /..%2f.env /app/..%2f..%2f.env; do
    check "$path" '400|403|404' "$(code "$base$path")"
done

echo "== No directory listing"
for path in /app/ /app/uploads/ /app/cache/ /app/languages/ /app/plugins/ /app/themes/proger-blog/ /wp/wp-includes/; do
    check "$path" '403|404' "$(code "$base$path")"
done

echo "== No script execution in writable directories"
for path in /app/uploads/probe.php /app/uploads/2026/01/probe.php /app/uploads/probe.php.jpg /app/uploads/probe.phtml \
    /app/uploads/probe.phar /app/uploads/probe.PHP /app/uploads/probe.jpg/probe.php /app/uploads/probe.jpg/index.php \
    /app/uploads/.user.ini /app/uploads/probe.svg /app/uploads/probe.html /app/cache/probe.php \
    /app/cache/supercache/probe.php /app/languages/probe.php; do
    check "$path" '403|404' "$(code "$base$path")"
done

echo "== REST API and accounts"
json=(-X POST -H 'Content-Type: application/json' -d '{"requests":[]}')
check "anonymous batch, pretty URL" '401|403' "$(code "${json[@]}" "$base/wp-json/batch/v1")"
check "anonymous batch, upper case" '401|403' "$(code "${json[@]}" "$base/wp-json/BATCH/v1")"
check "anonymous batch, query string" '401|403' "$(code "${json[@]}" "$base/?rest_route=/batch/v1")"
check "anonymous batch, encoded query" '401|403' "$(code "${json[@]}" "$base/?rest_route=%2Fbatch%2Fv1")"
check "anonymous batch, POST field" '401|403' "$(code --data-urlencode 'rest_route=/batch/v1' "$base/")"
check "anonymous batch, fake login cookie" '401|403' "$(code "${json[@]}" -H 'Cookie: wordpress_logged_in_x=1' "$base/wp-json/batch/v1")"
check "user list" '401|403' "$(code "$base/wp-json/wp/v2/users")"
check "user by ID" '401|403' "$(code "$base/wp-json/wp/v2/users/1")"
check "?author=1" 404 "$(code "$base/?author=1")"
check "registration" '302|403|404' "$(code "$base/wp/wp-login.php?action=register")"
check "admin area without login" 302 "$(code "$base/wp/wp-admin/")"
check "TRACE method" 405 "$(code -X TRACE "$base/")"

echo "== Headers"
headers="$(curl "${curl_args[@]}" -D - -o /dev/null "$base/" | tr -d '\r')"
has() { grep -qiE "$2" <<<"$headers" && check "$1" yes yes || check "$1" yes no; }
hasnt() { grep -qiE "$2" <<<"$headers" && check "$1" no yes || check "$1" no no; }
has "nosniff" '^x-content-type-options: nosniff$'
has "frame options" '^x-frame-options: SAMEORIGIN$'
has "referrer policy" '^referrer-policy: strict-origin-when-cross-origin$'
has "permissions policy" '^permissions-policy: '
has "CSP (enforced)" "^content-security-policy: .*frame-ancestors"
has "CSP (report only)" "^content-security-policy-report-only: default-src 'self'"
hasnt "no PHP version" '^x-powered-by:'
hasnt "no server version" '^server: .*[0-9]+\.[0-9]+'
hasnt "no pingback" '^x-pingback:'
[[ "$base" != https:* && -z "${2:-}" ]] || has "HSTS" '^strict-transport-security: max-age='
check "single frame options header" 1 "$(curl "${curl_args[@]}" -D - -o /dev/null "$base/wp/wp-login.php" | grep -ciE '^x-frame-options:')"

if [ "${TEST_RATE_LIMIT:-0}" = 1 ]; then
    echo "== Login rate limit"
    last=""
    for _ in $(seq 1 12); do
        last="$(code -d 'log=rate-limit-test&pwd=wrong' "$base/wp/wp-login.php")"
    done
    check "repeated login attempts" 429 "$last"
    check "login page still opens" 200 "$(code "$base/wp/wp-login.php")"
fi

echo
echo "passed: $passed, failed: $failed"
[ "$failed" -eq 0 ]
