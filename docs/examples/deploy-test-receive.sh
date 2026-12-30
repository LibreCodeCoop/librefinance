#!/bin/bash
# SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Receiver of the test instance (docs/DEPLOY-TEST.md). It is the only command the deploy key may
# run. The package comes on standard input; the request is "deploy <commit> <version> <sha256>".
# On any failure it puts back the previous application and the previous database.
set -euo pipefail
umask 077

# Settings of the server: APP_DIR, STATE_DIR and the functions occ, dump_database and restore_database.
# shellcheck source=/dev/null
source "${LIBREFINANCE_DEPLOY_CONFIG:-/etc/librefinance-deploy.conf}"
: "${APP_DIR:?}" "${STATE_DIR:?}"
mkdir -p "$STATE_DIR"

# Details stay on the server: the log of the workflow is public and gets one line. A lost
# connection does not stop a deploy half way either.
trap '' PIPE
exec 3>&1 >> "$STATE_DIR/deploy.log" 2>&1
answer() { echo "deploy: $*"; echo "deploy: $*" >&3 || true; }
fail() { answer "$*"; exit 1; }

request='^deploy ([0-9a-f]{40}) ([0-9]+(\.[0-9]+){3}) ([0-9a-f]{64})$'
[[ "${SSH_ORIGINAL_COMMAND:-}" =~ $request ]] || fail 'request refused'
commit="${BASH_REMATCH[1]}"; version="${BASH_REMATCH[2]}"; sum="${BASH_REMATCH[4]}"
echo "== $(date -u +%FT%TZ) $commit $version"

[ "$(basename "$APP_DIR")" = librefinance ] || fail 'APP_DIR must end in librefinance'
[ "$(stat -c %d "$APP_DIR")" = "$(stat -c %d "$STATE_DIR")" ] || fail 'APP_DIR and STATE_DIR must be in one file system'
exec 9> "$STATE_DIR/lock"
flock -n 9 || fail 'another deploy is running'
# Left by a deploy that neither finished nor was undone. Its backup must not be overwritten.
[ ! -e "$STATE_DIR/unfinished" ] || fail 'the last deploy needs a person on the server'
# The instance must say that it holds only synthetic data.
[ "$(occ config:system:get librefinance_synthetic_data)" = true ] || fail 'the instance is not marked as synthetic'

work="$(mktemp -d "$STATE_DIR/work.XXXXXX")"
trap 'rm -rf "$work"' EXIT
head -c 200000000 > "$work/package.tar.gz"
echo "$sum  $work/package.tar.gz" | sha256sum --check --status || fail 'the package does not match its checksum'
tar -tzf "$work/package.tar.gz" > "$work/names" || fail 'the package cannot be read'
if grep -qvE '^librefinance/' "$work/names" || grep -qE '(^|/)\.\.(/|$)' "$work/names"; then
  fail 'unexpected path in the package'
fi
tar -xzf "$work/package.tar.gz" -C "$work" --no-same-owner
[ -z "$(find "$work/librefinance" ! -type f ! -type d -print -quit)" ] || fail 'unexpected link in the package'
grep -qF "<version>$version</version>" "$work/librefinance/appinfo/info.xml" || fail 'the package has another version'
chmod -R u=rwX,go=rX "$work/librefinance"

record() { echo "$(date -u +%FT%TZ) $1 $commit $version" >> "$STATE_DIR/deploys.log"; }

undo() {
  trap '' INT TERM HUP
  trap - ERR
  set +e
  echo 'restoring the previous version'
  occ maintenance:mode --on
  # The upgrade may have changed files and tables: both go back together.
  if [ -d "$STATE_DIR/previous" ]; then
    if [ -d "$APP_DIR" ]; then mv "$APP_DIR" "$work/failed"; fi
    mv "$STATE_DIR/previous" "$APP_DIR" || lost=1
  fi
  restore_database < "$STATE_DIR/database.backup" || lost=1
  if [ -n "${lost:-}" ]; then
    # A half restored instance must not be used: it stays in maintenance mode.
    record rollback-failed
    fail 'failed, and the previous version could NOT be restored'
  fi
  occ maintenance:mode --off
  rm -f "$STATE_DIR/unfinished"
  record rolled-back
  fail 'failed; the previous version and database were restored'
}

occ maintenance:mode --on
if ! dump_database > "$work/database" || [ ! -s "$work/database" ]; then
  occ maintenance:mode --off
  fail 'the database backup failed; nothing was changed'
fi
rm -rf "$STATE_DIR/previous"
mv "$work/database" "$STATE_DIR/database.backup"

touch "$STATE_DIR/unfinished"
trap undo ERR INT TERM HUP
mv "$APP_DIR" "$STATE_DIR/previous"
mv "$work/librefinance" "$APP_DIR"
occ maintenance:mode --off
occ upgrade --no-interaction
[ "$(occ config:app:get librefinance installed_version)" = "$version" ]
status="$(occ status --output=json)"
[[ "$status" == *'"maintenance":false'* && "$status" == *'"needsDbUpgrade":false'* ]]
trap - ERR INT TERM HUP
rm -f "$STATE_DIR/unfinished"
record deployed
answer "$commit is running as $version"
