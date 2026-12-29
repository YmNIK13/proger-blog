#!/usr/bin/env bash
# Creates an env file with freshly generated secrets. Never overwrites a file and
# never prints a secret. Usage: bin/generate-env.sh https://proger.click [file]
set -euo pipefail

home="${1:?usage: bin/generate-env.sh <WP_HOME> [file]}"
file="${2:-.env}"
[[ "$home" =~ ^https?://[A-Za-z0-9.:-]+$ ]] || { echo "Invalid WP_HOME: $home (no trailing slash)" >&2; exit 1; }
[ ! -e "$file" ] || { echo "$file already exists, refusing to overwrite" >&2; exit 1; }

# Hex only: safe in shells, compose interpolation and dotenv files.
secret() { openssl rand -hex "$1"; }

umask 077
{
    echo "WP_ENV='production'"
    echo "WP_HOME='$home'"
    echo "WP_SITEURL='$home/wp'"
    echo "WP_CACHE=true"
    echo
    echo "DB_NAME='proger_blog'"
    echo "DB_USER='proger_blog'"
    echo "DB_HOST='db'"
    echo "DB_PASSWORD='$(secret 24)'"
    echo "MYSQL_ROOT_PASSWORD='$(secret 24)'"
    echo
    for name in AUTH_KEY SECURE_AUTH_KEY LOGGED_IN_KEY NONCE_KEY AUTH_SALT SECURE_AUTH_SALT LOGGED_IN_SALT NONCE_SALT; do
        echo "$name='$(secret 48)'"
    done
} > "$file"
echo "Created $file (mode 600)"
