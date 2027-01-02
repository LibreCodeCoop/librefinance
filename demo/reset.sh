#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
# Erases the whole demo and creates it again. Run it every night, and to start the first time.
#   LF_APP_DIR=/path/to/built/librefinance ./reset.sh
# The demo opens only if check.sh passes. Otherwise visitors see the maintenance page and the
# command fails, so the scheduler can warn the responsible person.
set -euo pipefail
cd "$(dirname "$0")"
: "${LF_APP_DIR:?folder of the built LibreFinance app}"
for file in appinfo/info.xml js/main.js css/main.css; do
  test -s "$LF_APP_DIR/$file" || { echo "LF_APP_DIR has no $file: use a release package, or build the app" >&2; exit 2; }
done
LF_APP_DIR="$(realpath "$LF_APP_DIR")"; export LF_APP_DIR
# New passwords every time. They are not written anywhere: nobody needs to sign in as administrator.
DEMO_DB_PASSWORD="$(openssl rand -hex 24)"; DEMO_ADMIN_PASSWORD="$(openssl rand -hex 24)"; DEMO_ADMIN_USER="admin-$(openssl rand -hex 6)"
export DEMO_DB_PASSWORD DEMO_ADMIN_PASSWORD DEMO_ADMIN_USER

docker compose rm --stop --force --volumes web cron db
if docker volume inspect librefinance-demo_html >/dev/null 2>&1; then docker volume rm librefinance-demo_html >/dev/null; fi
docker compose up --detach --force-recreate proxy
docker compose up --detach db web
echo 'Installing Nextcloud...'
for _ in $(seq 120); do
  if docker compose exec -T --user www-data web php occ app:list --enabled 2>/dev/null | grep -q librefinance_demo \
    && docker compose exec -T web curl --silent --fail --output /dev/null http://127.0.0.1/status.php; then ready=1; break; fi
  sleep 2
done
[ "${ready:-0}" = 1 ] || { echo 'FAIL: Nextcloud did not start; the demo stays closed' >&2; exit 1; }
./check.sh
docker compose exec -T --user www-data web php occ config:app:set librefinance_demo open --type boolean --value true >/dev/null
docker compose up --detach cron
echo 'The demo is open.'
