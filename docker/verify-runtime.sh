#!/bin/sh
# Read-only security checks of a running installation. Exit code 1 = findings.
set -u
status=0
finding() { echo "FINDING: $*"; status=1; }

echo "== Application files against the build manifest"
( cd /app && sha256sum --quiet -c integrity.sha256 ) || finding "application files differ from the image build"

echo "== WordPress core and plugins against wordpress.org checksums"
wp core verify-checksums || finding "core checksums"
wp plugin verify-checksums --all || finding "plugin checksums"

echo "== Executable or disguised files in writable directories"
found="$(find /app/web/app/uploads /app/web/app/cache -type f \
    \( -iname '*.php*' -o -iname '*.phtml' -o -iname '*.phar' -o -iname '*.svg' -o -iname '*.htm*' -o -iname '.user.ini' \) \
    ! -path '/app/web/app/cache/*' 2>/dev/null; \
    find /app/web/app/cache -type f \( -iname '*.php*' -o -iname '*.phar' \) 2>/dev/null \
        | while read -r file; do
            # WP Super Cache prefixes its own data files with a die() statement.
            [ "$(head -c 15 "$file")" = '<?php die(); ?>' ] || echo "$file"
        done)"
[ -z "$found" ] || finding "unexpected files:
$found"
found="$(grep -rlaE '<\?php|__HALT_COMPILER' /app/web/app/uploads 2>/dev/null)"
[ -z "$found" ] || finding "PHP code inside uploads:
$found"

echo "== Administrators"
wp user list --role=administrator --fields=ID,user_login,user_registered
admins="$(wp user list --role=administrator --format=count)"
[ "$admins" -le "${PROGER_EXPECTED_ADMINS:-1}" ] || finding "$admins administrators, expected at most ${PROGER_EXPECTED_ADMINS:-1}"

found="$(wp eval 'foreach (get_users(["role" => "administrator"]) as $u) { if (!class_exists("Two_Factor_Core") || !Two_Factor_Core::is_user_using_two_factor($u)) { echo $u->user_login, " "; } }')"
[ -z "$found" ] || finding "administrators without two-factor authentication: $found"

echo "== Known incident indicators"
count="$(wp post list --post_type=customize_changeset,user_request --post_status=any --format=count)"
[ "$count" -eq 0 ] || finding "$count customize_changeset / user_request records"
[ "$(wp option get users_can_register)" != "1" ] || finding "public registration is enabled"
count="$(wp eval 'global $wpdb; echo (int) $wpdb->get_var("SELECT (SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema = DATABASE()) + (SELECT COUNT(*) FROM information_schema.routines WHERE routine_schema = DATABASE()) + (SELECT COUNT(*) FROM information_schema.events WHERE event_schema = DATABASE())");')"
[ "$count" = "0" ] || finding "$count SQL triggers/routines/events"

[ "$status" -eq 0 ] && echo "OK: no findings"
exit "$status"
