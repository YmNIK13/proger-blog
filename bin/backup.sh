#!/usr/bin/env bash
# Backup of the clean stack: database dump + uploads + checksums.
# Usage: bin/backup.sh [target dir]. Copy the result off the server.
set -euo pipefail
cd "$(dirname "$0")/.."

compose=(docker compose -f docker-compose.prod.yml)
target="${1:-backups}/$(date -u +%Y%m%dT%H%M%SZ)"
umask 077
mkdir -p "$target"

"${compose[@]}" exec -T db sh -c \
    'MYSQL_PWD="$MYSQL_PASSWORD" exec mysqldump -u"$MYSQL_USER" --single-transaction --no-tablespaces --skip-triggers "$MYSQL_DATABASE"' \
    | gzip -9 > "$target/database.sql.gz"
"${compose[@]}" exec -T wp_php tar -C /app/web/app -cf - uploads | gzip -6 > "$target/uploads.tar.gz"
git rev-parse HEAD > "$target/git-revision" 2>/dev/null || true
( cd "$target" && sha256sum -- * > SHA256SUMS )

[[ "$(zcat "$target/database.sql.gz" | tail -n 1)" == *'Dump completed'* ]] || { echo "Database dump is incomplete" >&2; exit 1; }
echo "Backup written to $target"
