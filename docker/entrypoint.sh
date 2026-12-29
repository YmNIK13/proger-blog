#!/bin/sh
# Fail closed: refuse to start with weak secrets, as root, or when application
# code is writable. This script changes nothing: no chown, no chmod, no copying.
set -eu

fail() {
    echo "proger-entrypoint: $*" >&2
    exit 1
}

[ "$(id -u)" -ne 0 ] || fail "must not run as root"

for name in DB_NAME DB_USER DB_PASSWORD DB_HOST WP_HOME WP_SITEURL; do
    eval "value=\${$name:-}"
    [ -n "$value" ] || fail "$name is not set"
done

if [ "${WP_ENV:-production}" = "production" ]; then
    seen=" "
    for name in AUTH_KEY SECURE_AUTH_KEY LOGGED_IN_KEY NONCE_KEY AUTH_SALT SECURE_AUTH_SALT LOGGED_IN_SALT NONCE_SALT; do
        eval "value=\${$name:-}"
        [ "${#value}" -ge 48 ] || fail "$name is missing, a placeholder, or shorter than 48 characters (run bin/generate-env.sh)"
        case "$seen" in
            *" $value "*) fail "$name repeats another key or salt" ;;
        esac
        seen="$seen$value "
    done
    [ "${#DB_PASSWORD}" -ge 20 ] || fail "DB_PASSWORD is shorter than 20 characters"
fi

for path in proger-security.php two-factor/two-factor.php; do
    [ -s "/app/web/app/mu-plugins/$path" ] || fail "mu-plugin $path is missing from the image"
done

for path in /app /app/config /app/vendor /app/web /app/web/wp /app/web/app /app/web/app/plugins \
    /app/web/app/mu-plugins /app/web/app/themes /app/web/app/languages /app/web/app/wp-cache-config.php; do
    [ ! -w "$path" ] || fail "$path is writable by the PHP user"
done

for path in /app/web/app/uploads /app/web/app/cache; do
    [ -w "$path" ] || fail "$path is not writable (expected owner uid $(id -u))"
done

suspicious="$(find /app/web/app/uploads -type f \( -iname '*.php*' -o -iname '*.phtml' -o -iname '*.phar' -o -iname '.user.ini' \) 2>/dev/null | head -20)"
[ -z "$suspicious" ] || printf 'proger-entrypoint: WARNING executable files in uploads:\n%s\n' "$suspicious" >&2

exec "$@"
