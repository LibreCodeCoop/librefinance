#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
# Disposable Nextcloud + SQLite with this checkout mounted read-only.
# Usage: lab.sh up | down | occ <args...> | logs
set -euo pipefail
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
name="${LF_RUN_NAME:-librefinance-run}"
port="${LF_RUN_PORT:-18890}"
image="${LF_RUN_IMAGE:-nextcloud:35.0.4-apache}"
state="$root/build/run-lab"
env_file="$state/lab.env"

occ() { docker exec -u www-data "$name" php occ "$@"; }

case "${1:-}" in
  up)
    for asset in js/main.js js/admin.js css/main.css css/admin.css; do
      [ -s "$root/$asset" ] || { echo "Missing $asset: run npm run build first" >&2; exit 1; }
    done
    if docker container inspect "$name" >/dev/null 2>&1; then
      echo "$name already exists; run 'lab.sh down' for a fresh one" >&2; exit 1
    fi
    mkdir -p "$state"
    pass="$(openssl rand -hex 24)"
    (umask 077; printf 'LF_E2E_URL=http://127.0.0.1:%s\nLF_TEST_USER_PASS=%s\n' "$port" "$pass" > "$env_file")
    docker run -d --name "$name" -p "127.0.0.1:$port:80" \
      -e SQLITE_DATABASE=nextcloud -e NEXTCLOUD_ADMIN_USER=admin -e NEXTCLOUD_ADMIN_PASSWORD="$pass" \
      -e NEXTCLOUD_TRUSTED_DOMAINS=127.0.0.1 \
      -v "$root:/var/www/html/custom_apps/librefinance:ro" "$image" >/dev/null
    for _ in $(seq 90); do
      curl -fsS "http://127.0.0.1:$port/status.php" 2>/dev/null | grep -q '"installed":true' && break
      sleep 2
    done
    curl -fsS "http://127.0.0.1:$port/status.php" | grep '"installed":true'
    occ app:disable firstrunwizard
    occ config:system:set default_language --value pt_BR
    occ app:enable librefinance
    docker exec -u www-data -e OC_PASS="$pass" "$name" php occ user:add --password-from-env lfmaintestA
    occ user:setting lfmaintestA core lang pt_BR
    echo "READY http://127.0.0.1:$port (user lfmaintestA or admin; password in $env_file)"
    ;;
  down) docker rm -fv "$name"; rm -rf "$state" ;;
  occ) shift; occ "$@" ;;
  logs) docker exec "$name" tail -n "${2:-20}" /var/www/html/data/nextcloud.log ;;
  *) sed -n '4,5p' "$0"; exit 2 ;;
esac
