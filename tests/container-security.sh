#!/usr/bin/env bash
# Verifies isolation of a running LOCAL stack with harmless probe files.
# Usage: tests/container-security.sh <env file> <base URL>
set -uo pipefail
cd "$(dirname "$0")/.." || exit 1

compose=(docker compose --env-file "${1:?env file}" -f docker-compose.prod.yml)
base="${2:?base URL}"
probe="probe-$RANDOM$RANDOM"
failed=0
ok() { echo "ok    $1"; }
fail() { echo "FAIL  $1"; failed=1; }
expect_empty() { if [ -z "$2" ]; then ok "$1"; else fail "$1: $2"; fi; }
php_sh() { "${compose[@]}" exec -T wp_php sh -c "$1" 2>/dev/null; }

cleanup() { php_sh "rm -rf /app/web/app/uploads/$probe /app/web/app/cache/$probe"; }
trap cleanup EXIT

echo "== PHP in writable directories (real files, harmless content)"
php_sh "for d in uploads cache; do mkdir -p /app/web/app/\$d/$probe
    for n in t.php t.php.jpg t.phtml t.jpg; do printf '<?php echo \"EXECUTED-\", 6 * 7;' > /app/web/app/\$d/$probe/\$n; done; done"
for dir in uploads cache; do
    for name in t.php t.PHP t.php.jpg t.phtml t.jpg t.jpg/x.php t.jpg/index.php t.php/index.php; do
        if [[ "$(curl -s --path-as-is "$base/app/$dir/$probe/$name" | tr -d '\0')" == *EXECUTED-42* ]]; then fail "Nginx executed $dir/$name"; else ok "Nginx: $dir/$name is not executed"; fi
    done
done

# FastCGI spoken directly to PHP-FPM, as if the Nginx rules did not exist.
direct="$("${compose[@]}" exec -T wp_php php -r '
    function pair($k, $v) { return chr(strlen($k)) . chr(strlen($v)) . $k . $v; }
    foreach (["uploads", "cache"] as $dir) {
        foreach (["t.php", "t.php.jpg", "t.phtml"] as $name) {
            $s = fsockopen("127.0.0.1", 9000);
            $p = pair("SCRIPT_FILENAME", "/app/web/app/$dir/$argv[1]/$name") . pair("REQUEST_METHOD", "GET");
            fwrite($s, pack("CCnnxx", 1, 1, 1, 8) . pack("nCx5", 1, 0) . pack("CCnnxx", 1, 4, 1, strlen($p)) . $p . pack("CCnnxx", 1, 4, 1, 0) . pack("CCnnxx", 1, 5, 1, 0));
            if (str_contains(stream_get_contents($s), "EXECUTED-42")) { echo "$dir/$name "; }
        }
    }' "$probe" 2>/dev/null)"
expect_empty "PHP-FPM refuses them without Nginx as well" "$direct"

echo "== File system of the PHP container"
expect_empty "application and system paths are read-only" "$(php_sh '
    for p in /app/x /app/web/index.php /app/web/wp-config.php /app/web/wp/wp-login.php /app/web/app/x.php /app/web/app/plugins/x.php \
        /app/web/app/themes/proger-blog/functions.php /app/web/app/mu-plugins/x.php /app/web/app/wp-cache-config.php \
        /app/web/app/advanced-cache.php /app/web/app/languages/x /app/config/application.php /app/vendor/autoload.php \
        /usr/local/etc/php/conf.d/x.ini /usr/local/bin/x /etc/x; do ( : >> "$p" ) 2>/dev/null && echo "$p"; done; true')"
expect_empty "uploads, cache and /tmp are writable" "$(php_sh '
    for p in /app/web/app/uploads/.w /app/web/app/cache/.w /tmp/.w; do ( : >> "$p" ) 2>/dev/null && rm "$p" || echo "$p"; done')"
expect_empty "/tmp does not run binaries" "$(php_sh 'printf "#!/bin/sh\necho ran" > /tmp/e; chmod +x /tmp/e; /tmp/e; rm -f /tmp/e')"
expect_empty "no build or admin tools" "$(php_sh 'for t in gcc make git composer wp; do command -v $t; done')"

echo "== Privileges"
for service in nginx wp_php db; do
    status="$("${compose[@]}" exec -T "$service" cat /proc/1/status 2>/dev/null)"
    [ "$(awk '/^Uid:/ {print $2}' <<<"$status")" != 0 ] && ok "$service: PID 1 is not root" || fail "$service: PID 1 is root"
    [ "$(awk '/^CapEff:/ {print $2}' <<<"$status")" = 0000000000000000 ] && ok "$service: no capabilities" || fail "$service: has capabilities"
    [ "$(awk '/^NoNewPrivs:/ {print $2}' <<<"$status")" = 1 ] && ok "$service: no-new-privileges" || fail "$service: can gain privileges"
done

echo "== Network"
for service in wp_php db; do
    expect_empty "$service publishes no port" "$(docker inspect "$("${compose[@]}" ps -q "$service")" --format '{{range $p, $b := .NetworkSettings.Ports}}{{range $b}}{{.HostIp}}:{{.HostPort}} {{end}}{{end}}')"
done
expect_empty "Nginx listens on loopback only" "$(docker inspect "$("${compose[@]}" ps -q nginx)" --format '{{range $p, $b := .NetworkSettings.Ports}}{{range $b}}{{.HostIp}} {{end}}{{end}}' | tr ' ' '\n' | grep -v '^127\.0\.0\.1$' | grep .)"
"${compose[@]}" exec -T nginx nc -z -w 2 db 3306 >/dev/null 2>&1 && fail "Nginx can reach MySQL" || ok "Nginx cannot reach MySQL"
"${compose[@]}" exec -T db timeout 3 bash -c 'exec 3<>/dev/tcp/1.1.1.1/443' >/dev/null 2>&1 && fail "MySQL has internet access" || ok "MySQL has no internet access"

echo "== Secrets"
expect_empty "PHP does not receive the MySQL root password" "$(php_sh 'env | grep -o "^MYSQL_ROOT[^=]*"')"
for service in nginx wp_php; do
    image="$(docker inspect "$("${compose[@]}" ps -q "$service")" --format '{{.Image}}')"
    expect_empty "$service image has no secrets in ENV or history" "$( { docker image inspect "$image" --format '{{json .Config.Env}}'; docker history --no-trunc "$image"; } | grep -oE 'DB_PASSWORD=|(AUTH|NONCE|LOGGED_IN)_(KEY|SALT)=' | sort -u | tr '\n' ' ')"
done

exit "$failed"
