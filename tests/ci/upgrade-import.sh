#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Destructive ONLY inside uniquely named, disposable Nextcloud DB volumes.
# Retain historical Import schema and rows without needing the retired code.
set -Eeuo pipefail
umask 077

root="$(cd "$(dirname "$0")/../.." && pwd)"
cd "$root"
: "${LF_NEXTCLOUD_SOURCE:?An official checked-out Nextcloud server is required}"
: "${LF_UPGRADE_OLD_CORE_SOURCE:?Pinned pre-consolidation core source is required}"
for p in "$LF_NEXTCLOUD_SOURCE" "$LF_UPGRADE_OLD_CORE_SOURCE"; do
  test -d "$p"
  test -s "$p/version.php" || test -s "$p/appinfo/info.xml"
done
test -s "$root/appinfo/info.xml"

export LF_TEST_DATABASE="${LF_TEST_DATABASE:-pgsql}"
case "$LF_TEST_DATABASE" in
  pgsql|sqlite|mariadb|mysql) ;;
  *) echo 'Unsupported upgrade database engine' >&2; exit 2 ;;
esac
export LF_TEST_PASSWORD="$(openssl rand -hex 20)"
export LF_TEST_DB_ROOT_PASSWORD="$(openssl rand -hex 20)"
export LF_TEST_ADMIN_PASSWORD="$(openssl rand -hex 20)"
export LF_TEST_USER_PASS="$(openssl rand -hex 20)"
export LF_UPGRADE_CONFIG_DIR="$(mktemp -d /tmp/lf-import-upgrade-config.XXXXXX)"
export LF_UPGRADE_SCENARIO="${LF_UPGRADE_SCENARIO:-import}"
case "$LF_UPGRADE_SCENARIO" in
  import|saas|restore) ;;
  *) echo 'Unsupported upgrade fixture' >&2; exit 2 ;;
esac
# restore reuses the saas seed, snapshot and verify unchanged, then rehearses backup/restore.
saas_flow=no
restore_rehearsal=no
restore_chained=no
case "${LF_UPGRADE_RESTORE:-yes}" in
  yes|no|optional) ;;
  *) echo 'Unsupported LF_UPGRADE_RESTORE value (use yes, no or optional)' >&2; exit 2 ;;
esac
restore_optional=no
case "$LF_UPGRADE_SCENARIO" in
  saas)
    saas_flow=yes
    # The saas gate chains the restore rehearsal unless LF_UPGRADE_RESTORE=no.
    # An unsupported prerequisite fails (exit 3) unless LF_UPGRADE_RESTORE=optional.
    if [ "${LF_UPGRADE_RESTORE:-yes}" != no ]; then restore_rehearsal=yes; restore_chained=yes; fi
    if [ "${LF_UPGRADE_RESTORE:-yes}" = optional ]; then restore_optional=yes; fi
    ;;
  restore) saas_flow=yes; restore_rehearsal=yes ;;
esac
export COMPOSE_PROJECT_NAME="lf-${LF_UPGRADE_SCENARIO}-upgrade-$$"
export LF_UPGRADE_CORE_SOURCE="$LF_UPGRADE_OLD_CORE_SOURCE"
if [ "$saas_flow" = yes ]; then
  export LF_UPGRADE_SEED_SOURCE="$root/tests/ci/upgrade-saas-seed.php"
  export LF_UPGRADE_SNAPSHOT_SOURCE="$root/tests/ci/upgrade-saas-snapshot.php"
else
  export LF_UPGRADE_SEED_SOURCE="$root/tests/ci/upgrade-seed.php"
  export LF_UPGRADE_SNAPSHOT_SOURCE="$root/tests/ci/upgrade-snapshot.php"
fi
export LF_UPGRADE_SCHEMA_SOURCE="$root/tests/ci/legacy-import-schema.php"

compose() {
  if [[ "$LF_TEST_DATABASE" = mariadb || "$LF_TEST_DATABASE" = mysql ]]; then
    docker compose --profile "$LF_TEST_DATABASE" -f tests/ci/compose.yml -f tests/ci/compose-upgrade-import.yml "$@"
  else
    docker compose -f tests/ci/compose.yml -f tests/ci/compose-upgrade-import.yml "$@"
  fi
}
# Second, fully separate project for the restore rehearsal: own volumes, config dir and DB password.
restore_project=''
restore_config=''
restore_scratch=''
restore_password=''
restore_root_password=''
compose_restore() {
  COMPOSE_PROJECT_NAME="$restore_project" LF_UPGRADE_CONFIG_DIR="$restore_config" \
    LF_TEST_PASSWORD="$restore_password" LF_TEST_DB_ROOT_PASSWORD="$restore_root_password" compose "$@"
}
cleanup() {
  rc=$?
  trap - EXIT INT TERM
  if [ "$rc" -ne 0 ]; then
    if [ -z "$first_error" ] && [ -s "$first_error_file" ]; then first_error="$(head -n1 "$first_error_file")"; fi
    echo "FAIL: synthetic $LF_UPGRADE_SCENARIO upgrade; inspect the preceding first error." >&2
    if [ -n "$first_error" ]; then echo "FIRST ERROR: $first_error" >&2; fi
    compose ps || true
    if [ -n "$restore_project" ]; then
      echo "DIAGNOSTIC: restore copy state (synthetic, no credentials)" >&2
      compose_restore ps >&2 || true
      compose_restore logs --no-color --tail=40 nextcloud >&2 || true
    fi
  fi
  if [ -n "$restore_project" ]; then
    compose_restore exec -T --user root nextcloud chown -R "$(id -u):$(id -g)" /var/www/html/config >/dev/null 2>&1 || true
    compose_restore down --volumes --remove-orphans >/dev/null 2>&1 || true
  fi
  compose exec -T --user root nextcloud chown -R "$(id -u):$(id -g)" /var/www/html/config >/dev/null 2>&1 || true
  compose down --volumes --remove-orphans >/dev/null 2>&1 || true
  # Both project teardowns have run; host-directory removal failures must not change the exit status.
  if [ -n "$restore_config" ]; then rm -rf -- "$restore_config" || true; fi
  if [ -n "$restore_scratch" ]; then rm -rf -- "$restore_scratch" || true; fi
  rm -rf -- "$LF_UPGRADE_CONFIG_DIR" || true
  rm -f -- "$first_error_file" || true
  exit "$rc"
}
first_error=''
# The ERR trap also fires inside command substitutions (set -E), whose variable changes are lost
# to the parent shell: keep the record in a private file so the first failure always survives.
first_error_file="$(mktemp /tmp/lf-first-error.XXXXXX)"
# Record the first failing command (line and command text) so the cleanup report can name it.
# Command text may expand variables only inside already-quoted synthetic arguments; secrets are redacted.
# The record goes to the file only, never to stdout, so captured snapshots stay unchanged.
record_first_error() {
  local rc=$? line="$1" record
  if [ ! -s "$first_error_file" ]; then
    record="line $line exited $rc: ${BASH_COMMAND//$LF_TEST_PASSWORD/***}"
    record="${record//$LF_TEST_DB_ROOT_PASSWORD/***}"
    record="${record//$LF_TEST_ADMIN_PASSWORD/***}"
    record="${record//$LF_TEST_USER_PASS/***}"
    if [ -n "$restore_password" ]; then record="${record//$restore_password/***}"; fi
    if [ -n "$restore_root_password" ]; then record="${record//$restore_root_password/***}"; fi
    printf '%s\n' "$record" > "$first_error_file" 2>/dev/null || true
  fi
}
trap 'record_first_error $LINENO' ERR
trap cleanup EXIT INT TERM

# The official Nextcloud checkout is mounted read-only. Docker cannot create
# nested volume mountpoints inside it: pre-create them on the host checkout.
# This mirrors smoke.sh and is required on fresh GitHub Actions checkouts.
mkdir -p "$LF_NEXTCLOUD_SOURCE/data" "$LF_NEXTCLOUD_SOURCE/custom_apps/librefinance" \
  "$LF_NEXTCLOUD_SOURCE/custom_apps/librefinance_fieldtest"
# umask 077 protects the temporary credentials; the app mountpoints are
# public code, and must remain traversable by the container's www-data user.
chmod 755 "$LF_NEXTCLOUD_SOURCE/custom_apps" "$LF_NEXTCLOUD_SOURCE/custom_apps/librefinance" \
  "$LF_NEXTCLOUD_SOURCE/custom_apps/librefinance_fieldtest"
test -d "$LF_NEXTCLOUD_SOURCE/data"
test -d "$LF_NEXTCLOUD_SOURCE/custom_apps/librefinance"

# Registry pulls can be throttled; retry only database image pulls, never tests.
pull_database_images() {
  local services=(db)
  if [[ "$LF_TEST_DATABASE" = mariadb || "$LF_TEST_DATABASE" = mysql ]]; then
    services+=("$LF_TEST_DATABASE")
  fi
  local attempt
  for attempt in 1 2 3; do
    compose pull --quiet "${services[@]}" && return 0
    sleep $((attempt * 30))
  done
  return 1
}
pull_database_images
compose up -d --wait
compose exec -T --user root nextcloud chown -R www-data:www-data /var/www/html/config /var/www/html/data
if [ "$LF_TEST_DATABASE" = 'pgsql' ]; then
  compose exec -T --user www-data nextcloud php occ maintenance:install \
    --database pgsql --database-host db --database-name nextcloud \
    --database-user nextcloud --database-pass "$LF_TEST_PASSWORD" \
    --admin-user synthetictestadmin --admin-pass "$LF_TEST_ADMIN_PASSWORD" \
    --data-dir /var/www/html/data
elif [[ "$LF_TEST_DATABASE" = mariadb || "$LF_TEST_DATABASE" = mysql ]]; then
  compose exec -T --user www-data nextcloud php occ maintenance:install \
    --database mysql --database-host "$LF_TEST_DATABASE" --database-name nextcloud \
    --database-user nextcloud --database-pass "$LF_TEST_PASSWORD" \
    --admin-user synthetictestadmin --admin-pass "$LF_TEST_ADMIN_PASSWORD" \
    --data-dir /var/www/html/data
else
  compose exec -T --user www-data nextcloud php occ maintenance:install \
    --database sqlite --database-name nextcloud \
    --admin-user synthetictestadmin --admin-pass "$LF_TEST_ADMIN_PASSWORD" \
    --data-dir /var/www/html/data
fi

if [ "$LF_TEST_DATABASE" = mysql ]; then
  IFS=$'\t' read -r engine_version engine_isolation engine_binlog < <(compose exec -T -e MYSQL_PWD="$LF_TEST_PASSWORD" mysql mysql -u nextcloud -D nextcloud -N -B -e 'SELECT VERSION(), @@transaction_isolation, @@binlog_format')
  [[ "$engine_version" = 8.4.* && "$engine_isolation" = READ-COMMITTED && "$engine_binlog" = ROW ]]
  printf 'PASS: verified MySQL %s (%s, %s)\n' "$engine_version" "$engine_isolation" "$engine_binlog"
fi

compose exec -T --user www-data nextcloud php -r '
require "/var/www/html/config/config.php";
$CONFIG["appstoreenabled"] = false;
$CONFIG["apps_paths"] = [
    ["path" => "/var/www/html/apps", "url" => "/apps", "writable" => false],
    ["path" => "/var/www/html/custom_apps", "url" => "/custom_apps", "writable" => true],
];
file_put_contents("/var/www/html/config/config.php",
    "<?php\n\$CONFIG = " . var_export($CONFIG, true) . ";\n");
'
if [ -n "${LF_EXPECTED_NEXTCLOUD_MAJOR:-}" ]; then
  compose exec -T --user www-data nextcloud php occ status --output=json |
    python3 -c 'import json,sys; j=json.load(sys.stdin); assert j["installed"] and j["version"].split(".")[0]==sys.argv[1], "unexpected installed Nextcloud major"; print("PASS: verified actual Nextcloud",j["versionstring"])' "$LF_EXPECTED_NEXTCLOUD_MAJOR"
fi
compose exec -T --user www-data nextcloud php occ app:enable librefinance
compose exec -T --user www-data nextcloud php occ upgrade
compose exec -T -e OC_PASS="$LF_TEST_USER_PASS" --user www-data nextcloud \
  php occ user:add --password-from-env lfmaintestA

if [ "$saas_flow" = yes ]; then
  compose exec -T -e OC_PASS="$LF_TEST_USER_PASS" --user www-data nextcloud php occ user:add --password-from-env lfmaintestB
  compose exec -T --user www-data nextcloud php occ group:add lf_synth_legacy_upgrade
  compose exec -T --user www-data nextcloud php occ group:adduser lf_synth_legacy_upgrade lfmaintestB
  fixture_out="$(compose exec -T -e LF_UPGRADE_ACTION=seed -e LF_SYNTHETIC_SAAS_UPGRADE=yes \
    -e LF_TEST_USER_PASS="$LF_TEST_USER_PASS" \
    -e LF_BASE_URL="http://127.0.0.1/index.php/apps/librefinance/api" nextcloud php /tmp/upgrade-import-seed.php)"
  printf '%s\n' "$fixture_out"
  printf '%s\n' "$fixture_out" | grep -Eq '^ALL CHECKS PASSED: [1-9][0-9]*$'
  space_id="$(printf '%s\n' "$fixture_out" | sed -n 's/^SPACE_ID=\([1-9][0-9]*\)$/\1/p')"
  control_id="$(printf '%s\n' "$fixture_out" | sed -n 's/^CONTROL_SPACE_ID=\([1-9][0-9]*\)$/\1/p')"
  test -n "$space_id" && test -n "$control_id" && test "$space_id" != "$control_id"
  snapshot_saas() {
    compose exec -T -e LF_SYNTHETIC_SAAS_UPGRADE=yes -e LF_UPGRADE_PHASE="$1" \
      -e LF_UPGRADE_INTERMEDIATE_PHASE="${intermediate_phase:-no}" nextcloud php /tmp/upgrade-import-snapshot.php
  }
  before="$(snapshot_saas before)"
  test "$(printf '%s\n' "$before" | grep -c '^lf_spaces|')" -eq 2
  test "$(printf '%s\n' "$before" | grep -c '^lf_companies|')" -eq 2
  test "$(printf '%s\n' "$before" | grep -c '^lf_journals|')" -eq 4
  test "$(printf '%s\n' "$before" | grep -c '^lf_postings|')" -eq 8
  test "$(printf '%s\n' "$before" | grep -c '^lf_group_grants|')" -eq 1
  printf '%s\n' "$before" | grep -q '^lf_members|'
  printf '%s\n' "$before" | grep -q '^lf_audit|'
  # Use a real, reviewed SaaS-capable intermediate with a strictly later
  # migration in the target. Never pass off a same-version restart as an upgrade.
  intermediate_phase=no
  intermediate_version=0.18.38
  intermediate_commit=6c828473b763f92f62229097a13bb019d00fe0a6
  app_version() { sed -n 's/.*<version>\([^<]*\)<\/version>.*/\1/p' "$1/appinfo/info.xml"; }
  installed_version() { compose exec -T --user www-data nextcloud php occ config:app:get librefinance installed_version | tr -d '\r'; }
  target_version="$(app_version "$root")"
  if [ -n "${LF_UPGRADE_INTERMEDIATE_SOURCE:-}" ]; then
    test "$(git -C "$LF_UPGRADE_INTERMEDIATE_SOURCE" rev-parse HEAD)" = "$intermediate_commit"
    git -C "$LF_UPGRADE_INTERMEDIATE_SOURCE" diff --quiet HEAD --
    test "$(app_version "$LF_UPGRADE_INTERMEDIATE_SOURCE")" = "$intermediate_version"
    test -n "$target_version" && test "$target_version" != "$intermediate_version"
    test "$(printf '%s\n' "$intermediate_version" "$target_version" | sort -V | tail -n1)" = "$target_version"
    export LF_UPGRADE_CORE_SOURCE="$LF_UPGRADE_INTERMEDIATE_SOURCE"
    intermediate_phase=yes
  else
    export LF_UPGRADE_CORE_SOURCE="$root"
  fi
  compose up -d --no-deps --force-recreate nextcloud
  # A previous occ run may have left maintenance mode set; occ upgrade refuses to start then.
  # The recreated container's entrypoint may still be running its own upgrade (which holds
  # maintenance mode): retry with maintenance forced off instead of failing on that race.
  upgraded=no
  for attempt in 1 2 3 4 5 6; do
    compose exec -T --user www-data nextcloud php occ maintenance:mode --off || true
    compose exec -T --user www-data nextcloud php occ config:system:set maintenance --value=false --type=boolean || true
    if compose exec -T --user www-data nextcloud php occ upgrade; then upgraded=yes; break; fi
    echo "occ upgrade attempt $attempt did not complete; retrying after the container settles" >&2
    sleep 10
  done
  test "$upgraded" = yes
  compose exec -T --user www-data nextcloud php occ maintenance:mode --off || true
  compose exec -T -e LF_SYNTHETIC_LEDGER_INDEX=yes nextcloud php \
    /var/www/html/custom_apps/librefinance/tests/ci/check-ledger-index.php
  if [ "$intermediate_phase" = yes ]; then
    test "$(installed_version)" = "$intermediate_version"
  fi
  after="$(snapshot_saas after)"
  if [ "$before" != "$after" ]; then
    echo 'FAIL: original accounting rows or permissions changed across the SaaS upgrade' >&2
    diff -u <(printf '%s\n' "$before") <(printf '%s\n' "$after") || true
    exit 1
  fi
  echo 'PASS: byte-equivalent historical rows and no inferred SaaS ownership'
  if ! verify_out="$(compose exec -T -e LF_SYNTHETIC_SAAS_UPGRADE=yes -e LF_UPGRADE_ACTION=verify \
    -e LF_TEST_USER_PASS="$LF_TEST_USER_PASS" -e LF_TEST_ADMIN_PASSWORD="$LF_TEST_ADMIN_PASSWORD" \
    -e LF_UPGRADE_SPACE_ID="$space_id" -e LF_UPGRADE_CONTROL_SPACE_ID="$control_id" \
    -e LF_BASE_URL="http://127.0.0.1/index.php/apps/librefinance/api" nextcloud php /tmp/upgrade-import-seed.php 2>&1)"; then
    printf '%s\n' "$verify_out" >&2
    exit 1
  fi
  printf '%s\n' "$verify_out"
  printf '%s\n' "$verify_out" | grep -Eq '^ALL CHECKS PASSED: [1-9][0-9]*$'
  printf '%s\n' "$verify_out" | grep -Fxq 'PASS: administrator sees review requirement, not inferred SaaS ownership'
  test "$after" = "$(snapshot_saas after)"
  echo 'ALL CHECKS PASSED: SaaS legacy upgrade, exact rows, classification and unchanged permissions'

  # ---- Real chained post-SaaS upgrade, or explicitly local same-source rehearsal ----
  # Seed populated governance at the verified intermediate, then switch to the
  # current target and prove the actual installed version and all captured rows.
  # A local run without the optional historical checkout still tests restart
  # idempotency but must not claim a version transition.
  post_saas=no
  post_snapshot() {
    compose exec -T -e LF_SYNTHETIC_SAAS_UPGRADE=yes -e LF_UPGRADE_POST_SAAS=yes -e LF_UPGRADE_PHASE=after \
      -e LF_UPGRADE_INTERMEDIATE_PHASE="$intermediate_phase" nextcloud php /tmp/upgrade-import-snapshot.php
  }
  post_action() { # postseed|postverify: sets post_out, requires every check to pass
    # Runs as www-data: this action writes through the app services (SQLite files must stay owned by it).
    if ! post_out="$(compose exec -T --user www-data -e LF_SYNTHETIC_SAAS_UPGRADE=yes -e LF_UPGRADE_ACTION="$1" \
      -e LF_TEST_USER_PASS="$LF_TEST_USER_PASS" -e LF_TEST_ADMIN_PASSWORD="$LF_TEST_ADMIN_PASSWORD" \
      -e LF_BASE_URL="http://127.0.0.1/index.php/apps/librefinance/api" nextcloud php /tmp/upgrade-import-seed.php 2>&1)"; then
      printf '%s\n' "$post_out" >&2
      exit 1
    fi
    printf '%s\n' "$post_out"
    printf '%s\n' "$post_out" | grep -Eq '^ALL CHECKS PASSED: [1-9][0-9]*$'
  }
  compose exec -T -e OC_PASS="$LF_TEST_USER_PASS" --user www-data nextcloud php occ user:add --password-from-env lfpostsaasP
  compose exec -T -e OC_PASS="$LF_TEST_USER_PASS" --user www-data nextcloud php occ user:add --password-from-env lfpostsaasQ
  post_action postseed
  post_before="$(post_snapshot)"
  test "$(printf '%s\n' "$post_before" | grep -c '^post_saas:lf_environments|')" -eq 3
  test "$(printf '%s\n' "$post_before" | grep -c '^post_saas:lf_environment_groups|')" -eq 3
  test "$(printf '%s\n' "$post_before" | grep -c '^post_saas:lf_environment_spaces|')" -eq 3
  test "$(printf '%s\n' "$post_before" | grep -c '^post_saas:lf_saas_external_grants|')" -eq 1
  test "$(printf '%s\n' "$post_before" | grep -c '^post_saas:lf_saas_external_audit|')" -eq 1
  printf '%s\n' "$post_before" | grep -q '^post_saas:lf_environment_audit|'
  chained="$intermediate_phase"
  if [ "$chained" = yes ]; then
    test "$(installed_version)" = "$intermediate_version"
    export LF_UPGRADE_CORE_SOURCE="$root"
    intermediate_phase=no
  fi
  compose up -d --no-deps --force-recreate nextcloud
  upgraded=no
  for attempt in 1 2 3 4 5 6; do
    compose exec -T --user www-data nextcloud php occ maintenance:mode --off || true
    compose exec -T --user www-data nextcloud php occ config:system:set maintenance --value=false --type=boolean || true
    if compose exec -T --user www-data nextcloud php occ upgrade; then upgraded=yes; break; fi
    echo "post-SaaS occ upgrade attempt $attempt did not complete; retrying after the container settles" >&2
    sleep 10
  done
  test "$upgraded" = yes
  compose exec -T --user www-data nextcloud php occ maintenance:mode --off || true
  post_after="$(post_snapshot)"
  if [ "$post_before" != "$post_after" ]; then
    echo 'FAIL: post-SaaS environments, invitations, grants or audit rows changed across the second upgrade' >&2
    diff -u <(printf '%s\n' "$post_before") <(printf '%s\n' "$post_after") || true
    exit 1
  fi
  if [ "$chained" = yes ]; then
    test "$(installed_version)" = "$target_version"
    compose exec -T -e LF_SYNTHETIC_LEDGER_INDEX=yes nextcloud php \
      /var/www/html/custom_apps/librefinance/tests/ci/check-ledger-index.php
    echo "PASS: byte-equal post-SaaS rows across real upgrade $intermediate_version -> $target_version"
  else
    echo 'PASS: byte-equal post-SaaS rows across the same-source restart/idempotency rehearsal (no version transition)'
  fi
  post_action postverify
  printf '%s\n' "$post_out" | grep -Fxq 'RESULT|upgrade-saas-seed-postverify|status=passed'
  echo "RESULT|upgrade-post-saas-summary|engine=${LF_TEST_DATABASE:-unknown}|intermediate_phase=${chained}|phases=postseed,byte-equal-post_saas-snapshot,postverify|marker=RESULT|upgrade-saas-seed-postverify|status=passed"
  if [ "$chained" = yes ]; then
    echo "RESULT|upgrade-chain-summary|engine=$LF_TEST_DATABASE|from=$intermediate_version|to=$target_version|commit=$intermediate_commit|status=passed"
    echo 'ALL CHECKS PASSED: chained post-SaaS upgrade, suspension, recovery, group deletion and invitation expiry'
    # postverify deliberately restores the instance sharing policy, recording
    # a new policy revision. Snapshot the post-verification state for restart.
    restart_before="$(post_snapshot)"
    compose up -d --no-deps --force-recreate nextcloud
    upgraded=no
    for attempt in 1 2 3 4 5 6; do
      compose exec -T --user www-data nextcloud php occ maintenance:mode --off || true
      compose exec -T --user www-data nextcloud php occ config:system:set maintenance --value=false --type=boolean || true
      if compose exec -T --user www-data nextcloud php occ upgrade; then upgraded=yes; break; fi
      sleep 10
    done
    test "$upgraded" = yes
    compose exec -T --user www-data nextcloud php occ maintenance:mode --off || true
    test "$(installed_version)" = "$target_version"
    test "$restart_before" = "$(post_snapshot)"
    echo 'PASS: byte-equal post-SaaS rows across target restart'
  else
    echo 'ALL CHECKS PASSED: post-SaaS restart/idempotency rehearsal (same source, no version transition), suspension, recovery, group deletion and invitation expiry'
  fi
  # The restore rehearsal compares the (now post-SaaS) instance with its restored copy.
  post_saas=yes
  after="$(post_snapshot)"
  if [ "$restore_rehearsal" != yes ]; then exit; fi

  # ---- LF_UPGRADE_SCENARIO=restore: disposable backup and separate-instance restore rehearsal ----
  # Strict by default (exit 3), including when chained from saas, so a green job proves the restore ran.
  # Only the explicit opt-out LF_UPGRADE_RESTORE=optional keeps the already-passed saas gate and exits 0.
  unsupported() {
    local line="UNSUPPORTED restore combination ($LF_TEST_DATABASE): $1"
    if [ "$restore_optional" = yes ]; then
      echo "$line" >&2
      echo "$line"
      if [ -n "${GITHUB_STEP_SUMMARY:-}" ]; then printf '%s\n' "$line" >> "$GITHUB_STEP_SUMMARY" || true; fi
      exit 0
    fi
    echo "$line" >&2
    exit 3
  }
  seed_action() { # runner action: sets seed_out, requires every check to pass
    local runner="$1" action="$2"
    if ! seed_out="$("$runner" exec -T -e LF_SYNTHETIC_SAAS_UPGRADE=yes -e LF_UPGRADE_ACTION="$action" \
      -e LF_TEST_USER_PASS="$LF_TEST_USER_PASS" -e LF_TEST_ADMIN_PASSWORD="$LF_TEST_ADMIN_PASSWORD" \
      -e LF_UPGRADE_SPACE_ID="$space_id" -e LF_UPGRADE_CONTROL_SPACE_ID="$control_id" \
      -e LF_BASE_URL="http://127.0.0.1/index.php/apps/librefinance/api" nextcloud php /tmp/upgrade-import-seed.php 2>&1)"; then
      printf '%s\n' "$seed_out" >&2
      exit 1
    fi
    printf '%s\n' "$seed_out"
    printf '%s\n' "$seed_out" | grep -Eq '^ALL CHECKS PASSED: [1-9][0-9]*$'
  }
  snapshot_on() { # runner
    "$1" exec -T -e LF_SYNTHETIC_SAAS_UPGRADE=yes -e LF_UPGRADE_POST_SAAS="$post_saas" -e LF_UPGRADE_PHASE=after nextcloud php /tmp/upgrade-import-snapshot.php
  }
  # Independent constants: cents, invoice, tax, obligation, logo digest and journal counts.
  assert_evidence() {
    local pair
    for pair in cash_main=12345 cash_control=6789 invoice_total=12345 invoice_tax=2000 obligation_paid=12345 \
      logo_sha256=a39ef054ed053763632a8b53c28255db11c7d5fdc1b8615a791ec715e86bfca7 \
      journals_main=3 journals_control=1; do
      printf '%s\n' "$1" | grep -Fxq "EVIDENCE|${pair%%=*}|${pair#*=}" \
        || { echo "FAIL: independent evidence mismatch for ${pair%%=*}" >&2; exit 1; }
    done
  }
  # SHA-256 over the stored statement rows (ordered snapshot lines, not API output).
  statement_hash() { printf '%s\n' "$1" | grep '^lfb_transactions|' | sha256sum | cut -d' ' -f1; }
  replay_keys=(upgrade-saas-receipt upgrade-saas-expense upgrade-personal-receipt)

  # Only a probe that ran and reported exit 42 (tool missing) is UNSUPPORTED; any other failure
  # (container stopped, compose error) is an execution failure and stays fatal, chained or not.
  probe_tools() { # message, compose args...
    local msg="$1" probe_rc=0
    shift
    "$@" || probe_rc=$?
    if [ "$probe_rc" -eq 42 ]; then
      unsupported "$msg"
    elif [ "$probe_rc" -ne 0 ]; then
      echo "FAIL: restore prerequisite probe could not run (exit $probe_rc)" >&2
      exit 3
    fi
  }
  case "$LF_TEST_DATABASE" in
    pgsql) probe_tools 'pg_dump/psql not available in the db service' \
      compose exec -T db sh -c 'command -v pg_dump >/dev/null && command -v psql >/dev/null || exit 42' ;;
    mariadb) probe_tools 'mariadb-dump/mariadb not available in the mariadb service' \
      compose exec -T mariadb sh -c 'command -v mariadb-dump >/dev/null && command -v mariadb >/dev/null || exit 42' ;;
    mysql) probe_tools 'mysqldump/mysql not available in the mysql service' \
      compose exec -T mysql sh -c 'command -v mysqldump >/dev/null && command -v mysql >/dev/null || exit 42' ;;
    sqlite) probe_tools 'SQLite database file not found in the nextcloud service' \
      compose exec -T nextcloud sh -c 'test -s /var/www/html/data/nextcloud.db || exit 42' ;;
  esac
  probe_tools 'tar not available in the nextcloud service' \
    compose exec -T nextcloud sh -c 'command -v tar >/dev/null || exit 42'

  # Engine and Nextcloud versions for the retained evidence (no credentials involved).
  case "$LF_TEST_DATABASE" in
    pgsql) engine_version="$(compose exec -T db pg_dump --version 2>/dev/null | head -n1 | tr -d '\r')" || engine_version='' ;;
    mariadb) engine_version="$(compose exec -T mariadb mariadb-dump --version 2>/dev/null | head -n1 | tr -d '\r')" || engine_version='' ;;
    mysql) engine_version="$(compose exec -T mysql mysqldump --version 2>/dev/null | head -n1 | tr -d '\r')" || engine_version='' ;;
    sqlite) engine_version="$(compose exec -T nextcloud sqlite3 --version 2>/dev/null | head -n1 | tr -d '\r')" || engine_version=''
      if [ -z "$engine_version" ]; then
        engine_version="sqlite $(compose exec -T nextcloud php -r 'echo SQLite3::version()["versionString"];' 2>/dev/null | tr -d '\r')" || engine_version=''
      fi ;;
  esac
  : "${engine_version:=unknown}"
  nc_version="$(compose exec -T --user www-data nextcloud php occ status 2>/dev/null | tr -d '\r' | sed -n 's/^ *- versionstring: *//p' | head -n1)" || nc_version=''
  : "${nc_version:=unknown}"

  # (1) pre-backup reference, taken from the upgraded original.
  seed_action compose evidence
  evidence_before="$seed_out"
  assert_evidence "$evidence_before"
  statement_before="$(statement_hash "$after")"
  test -n "$statement_before"
  test "$(printf '%s\n' "$after" | grep -c '^lfb_transactions|')" -eq 2

  # (2) engine-native backup of the running original, writes paused by maintenance mode.
  scratch_base="$HOME/projects/.tmp/agent-tmp"
  mkdir -p "$scratch_base"
  restore_scratch="$(mktemp -d "$scratch_base/lf-restore.XXXXXX")"
  compose exec -T --user www-data nextcloud php occ maintenance:mode --on
  case "$LF_TEST_DATABASE" in
    pgsql) compose exec -T -e PGPASSWORD="$LF_TEST_PASSWORD" db pg_dump -U nextcloud -d nextcloud \
      --no-owner --no-privileges > "$restore_scratch/db.sql" ;;
    mariadb) compose exec -T -e MYSQL_PWD="$LF_TEST_PASSWORD" mariadb mariadb-dump -u nextcloud \
      --single-transaction nextcloud > "$restore_scratch/db.sql" ;;
    mysql) compose exec -T -e MYSQL_PWD="$LF_TEST_PASSWORD" mysql mysqldump -u nextcloud \
      --single-transaction --no-tablespaces --set-gtid-purged=OFF --column-statistics=0 nextcloud > "$restore_scratch/db.sql" ;;
    sqlite) compose exec -T nextcloud cat /var/www/html/data/nextcloud.db > "$restore_scratch/nextcloud.db" ;;
  esac
  compose exec -T --user root nextcloud tar -C /var/www/html -cf - data > "$restore_scratch/data.tar"
  compose exec -T nextcloud cat /var/www/html/config/config.php > "$restore_scratch/config.php"
  compose exec -T --user www-data nextcloud php occ maintenance:mode --off
  test -s "$restore_scratch/data.tar" && test -s "$restore_scratch/config.php"
  if [ "$LF_TEST_DATABASE" = sqlite ]; then test -s "$restore_scratch/nextcloud.db"; else test -s "$restore_scratch/db.sql"; fi
  echo 'PASS: engine-native backup, data directory and config.php archived in the scratch directory'

  # (3) separate compose project: own volumes, config directory and database password.
  restore_password="$(openssl rand -hex 20)"
  restore_root_password="$(openssl rand -hex 20)"
  restore_config="$restore_scratch/config"
  mkdir -p "$restore_config"
  restore_project="lf-restore-copy-$$"
  test "$restore_project" != "$COMPOSE_PROJECT_NAME"
  compose_restore up -d --wait
  # `--wait` returns once the container runs; its entrypoint may still be syncing the source tree and
  # inspecting config/. Writing the restored files into that window races the entrypoint, so wait
  # until Apache reports it is serving (the entrypoint has then finished).
  restore_ready=no
  for attempt in $(seq 1 30); do
    if compose_restore logs --no-color nextcloud 2>&1 | grep -q 'resuming normal operations'; then restore_ready=yes; break; fi
    sleep 2
  done
  test "$restore_ready" = yes
  compose_restore exec -T --user root nextcloud chown -R www-data:www-data /var/www/html/config /var/www/html/data
  compose_restore exec -T --user root nextcloud tar -C /var/www/html -xf - < "$restore_scratch/data.tar"
  compose_restore exec -T --user root nextcloud sh -c 'cat > /var/www/html/config/config.php' < "$restore_scratch/config.php"
  case "$LF_TEST_DATABASE" in
    pgsql) compose_restore exec -T -e PGPASSWORD="$restore_password" db psql -q -o /dev/null -U nextcloud -d nextcloud \
      -v ON_ERROR_STOP=1 < "$restore_scratch/db.sql" ;;
    mariadb) compose_restore exec -T -e MYSQL_PWD="$restore_password" mariadb mariadb -u nextcloud nextcloud \
      < "$restore_scratch/db.sql" ;;
    mysql) compose_restore exec -T -e MYSQL_PWD="$restore_password" mysql mysql -u nextcloud nextcloud \
      < "$restore_scratch/db.sql" ;;
    sqlite) compose_restore exec -T --user root nextcloud sh -c 'cat > /var/www/html/data/nextcloud.db' \
      < "$restore_scratch/nextcloud.db" ;;
  esac
  compose_restore exec -T --user root nextcloud chown -R www-data:www-data /var/www/html/config /var/www/html/data
  # Point the copy at its own database, data directory and freshly generated database secret.
  compose_restore exec -T --user www-data -e RESTORE_DB_ENGINE="$LF_TEST_DATABASE" \
    -e RESTORE_DB_PASSWORD="$restore_password" nextcloud php -r '
require "/var/www/html/config/config.php";
$CONFIG["datadirectory"] = "/var/www/html/data";
$CONFIG["dbname"] = "nextcloud";
// The archived config was captured while writes were paused; the copy must start writable.
$CONFIG["maintenance"] = false;
$engine = getenv("RESTORE_DB_ENGINE");
if ($engine === "pgsql") { $CONFIG["dbhost"] = "db"; }
if (in_array($engine, ["mariadb", "mysql"], true)) { $CONFIG["dbhost"] = $engine; }
if ($engine !== "sqlite") {
    // Same role name the isolated database service creates; the password is a fresh secret of the copy.
    $CONFIG["dbuser"] = "nextcloud";
    $CONFIG["dbpassword"] = getenv("RESTORE_DB_PASSWORD");
}
file_put_contents("/var/www/html/config/config.php",
    "<?php\n\$CONFIG = " . var_export($CONFIG, true) . ";\n");
'
  # A per-database dump carries no cluster roles or credential state: set the restored role's secret
  # explicitly, then prove a real authenticated connection from the copy before any occ command.
  case "$LF_TEST_DATABASE" in
    pgsql) printf "ALTER ROLE nextcloud WITH LOGIN PASSWORD '%s';\n" "$restore_password" \
      | compose_restore exec -T -e PGPASSWORD="$restore_password" db psql -q -o /dev/null -U nextcloud -d nextcloud -v ON_ERROR_STOP=1 ;;
    mariadb) printf "ALTER USER 'nextcloud'@'%%' IDENTIFIED BY '%s';\nFLUSH PRIVILEGES;\n" "$restore_password" \
      | compose_restore exec -T -e MYSQL_PWD="$restore_root_password" mariadb mariadb -u root ;;
    mysql) printf "ALTER USER 'nextcloud'@'%%' IDENTIFIED BY '%s';\nFLUSH PRIVILEGES;\n" "$restore_password" \
      | compose_restore exec -T -e MYSQL_PWD="$restore_root_password" mysql mysql -u root ;;
  esac
  if [ "$LF_TEST_DATABASE" != sqlite ]; then
    restore_db_ok=no
    for attempt in $(seq 1 15); do
      if compose_restore exec -T --user www-data -e RESTORE_DB_ENGINE="$LF_TEST_DATABASE" \
        -e RESTORE_DB_PASSWORD="$restore_password" nextcloud php -r '
$e = getenv("RESTORE_DB_ENGINE");
$dsn = $e === "pgsql" ? "pgsql:host=db;dbname=nextcloud" : "mysql:host=" . $e . ";dbname=nextcloud";
try { new PDO($dsn, "nextcloud", getenv("RESTORE_DB_PASSWORD"), [PDO::ATTR_TIMEOUT => 5]); exit(0); }
catch (Throwable $t) { fwrite(STDERR, "authenticated connection failed (SQLSTATE " . $t->getCode() . ")\n"); exit(1); }'; then
        restore_db_ok=yes; break
      fi
      sleep 2
    done
    if [ "$restore_db_ok" != yes ]; then
      echo 'FAIL: restored instance cannot authenticate to its isolated database' >&2
      exit 1
    fi
    echo 'PASS: restored instance authenticates to its isolated database'
  fi
  # occ may print notices before the value (e.g. limited-command warnings); keep only the last line.
  # Read config.php directly: `occ config:system:get` exits 1 silently on a copy that is still settling.
  restored_datadir="$(compose_restore exec -T --user www-data nextcloud php -r '
require "/var/www/html/config/config.php";
echo $CONFIG["datadirectory"] ?? "";' | tr -d '\r' | tail -n1)" || restored_datadir=''
  if [ "$restored_datadir" != /var/www/html/data ]; then
    echo "FAIL: restored copy does not use its own data directory (got: $restored_datadir)" >&2
    exit 1
  fi
  # The restored copy may still be settling (maintenance flag, caches): retry like the saas upgrade does.
  restore_upgraded=no
  for attempt in 1 2 3 4 5 6; do
    compose_restore exec -T --user www-data nextcloud php occ maintenance:mode --off || true
    if restore_occ_out="$(compose_restore exec -T --user www-data nextcloud php occ upgrade 2>&1)"; then
      printf '%s\n' "$restore_occ_out"
      restore_upgraded=yes; break
    fi
    # Keep the real failure visible (SQLSTATE, message) while never printing database secrets.
    restore_occ_out="${restore_occ_out//$restore_password/***}"
    restore_occ_out="${restore_occ_out//$restore_root_password/***}"
    restore_occ_out="${restore_occ_out//$LF_TEST_PASSWORD/***}"
    printf '%s\n' "$restore_occ_out" | grep -Ev '^#[0-9]+ ' | tail -n 15 >&2 || true
    echo "restored copy: occ upgrade attempt $attempt did not complete; retrying" >&2
    sleep 10
  done
  test "$restore_upgraded" = yes
  compose_restore exec -T --user www-data nextcloud php occ maintenance:mode --off

  # (4) independent verification of the restored instance.
  restored="$(snapshot_on compose_restore)"
  if [ "$after" != "$restored" ]; then
    echo 'FAIL: restored rows differ from the pre-backup snapshot' >&2
    diff -u <(printf '%s\n' "$after") <(printf '%s\n' "$restored") || true
    exit 1
  fi
  echo 'PASS: restored snapshot is byte-identical to the pre-backup snapshot'
  seed_action compose_restore evidence
  evidence_restored="$seed_out"
  assert_evidence "$evidence_restored"
  test "$(statement_hash "$restored")" = "$statement_before"
  seed_action compose_restore verify
  printf '%s\n' "$seed_out" | grep -Fxq 'PASS: administrator sees review requirement, not inferred SaaS ownership'
  seed_action compose_restore replay
  for key in "${replay_keys[@]}"; do
    printf '%s\n' "$seed_out" | grep -Fq "PASS replay saved idempotency key $key" \
      || { echo "FAIL: replay of $key was not accepted as an existing record" >&2; exit 1; }
  done
  printf '%s\n' "$seed_out" | grep -Fxq 'EVIDENCE|journals_main_after_replay|3'
  printf '%s\n' "$seed_out" | grep -Fxq 'EVIDENCE|journals_control_after_replay|1'
  test "$restored" = "$(snapshot_on compose_restore)"
  echo 'PASS: idempotent replay returned existing records and created no journals'
  seed_action compose_restore revoke
  echo 'PASS: revocation of lfmaintestB is enforced on the restored copy'

  # (5) the original must be untouched by the restore and by the copy's revocation.
  test "$after" = "$(snapshot_on compose)"
  seed_action compose evidence
  assert_evidence "$seed_out"
  seed_action compose verify
  echo 'ALL CHECKS PASSED: synthetic backup, separate restore, exact totals, hashes, replay and revocation'

  # (6) deterministic retained evidence: synthetic values only, no credentials.
  ev() { printf '%s\n' "$evidence_restored" | sed -n "s/^EVIDENCE|$1|//p" | head -n1; }
  evidence_block="$(printf '%s\n' \
    'RESTORE-EVIDENCE-BEGIN' \
    "scenario=$LF_UPGRADE_SCENARIO chained_from_saas=$restore_chained" \
    "database=$LF_TEST_DATABASE" \
    "engine_version=$engine_version" \
    "nextcloud_version=$nc_version" \
    "cash_main=$(ev cash_main)" \
    "cash_control=$(ev cash_control)" \
    "invoice_total=$(ev invoice_total)" \
    "invoice_tax=$(ev invoice_tax)" \
    "obligation_paid=$(ev obligation_paid)" \
    "logo_sha256=$(ev logo_sha256)" \
    "journals_main=$(ev journals_main)" \
    "journals_control=$(ev journals_control)" \
    "statement_rows_sha256=$statement_before" \
    "snapshot_byte_comparison=identical" \
    "replay_keys=${replay_keys[*]}" \
    'replay_result=existing records returned, no journals created' \
    'revocation_result=lfmaintestB revoked on restored copy, original verified unchanged' \
    'RESTORE-EVIDENCE-END')"
  printf '%s\n' "$evidence_block"
  if [ -n "${GITHUB_STEP_SUMMARY:-}" ]; then
    { printf '### Restore rehearsal (%s)\n\n```\n' "$LF_TEST_DATABASE"; printf '%s\n' "$evidence_block"; printf '```\n'; } >> "$GITHUB_STEP_SUMMARY" || true
  fi
  # Self-check the retained evidence: a green run must really contain a complete, identical restore result.
  check_evidence() {
    local blk="$1" k v
    printf '%s\n' "$blk" | grep -Fxq 'RESTORE-EVIDENCE-BEGIN' || return 1
    printf '%s\n' "$blk" | grep -Fxq 'RESTORE-EVIDENCE-END' || return 1
    printf '%s\n' "$blk" | grep -Fxq 'snapshot_byte_comparison=identical' || return 1
    if printf '%s\n' "$blk" | grep -q 'UNSUPPORTED'; then return 1; fi
    for k in engine_version nextcloud_version cash_main cash_control invoice_total invoice_tax \
      obligation_paid logo_sha256 journals_main journals_control statement_rows_sha256; do
      v="$(printf '%s\n' "$blk" | sed -n "s/^$k=//p" | head -n1)"
      if [ -z "${v//[[:space:]]/}" ]; then echo "FAIL: restore evidence field $k is empty" >&2; return 1; fi
    done
  }
  if ! check_evidence "$evidence_block"; then
    echo 'FAIL: restore evidence block is incomplete' >&2
    exit 1
  fi
  exit 0
fi

if fixture_out="$(compose exec -T -e LF_UPGRADE_ACTION=seed \
  -e LF_TEST_USER_PASS="$LF_TEST_USER_PASS" \
  -e LF_BASE_URL="http://127.0.0.1/index.php/apps/librefinance/api" \
  nextcloud php /tmp/upgrade-import-seed.php 2>&1)"; then
  printf '%s\n' "$fixture_out"
else
  printf '%s\n' "$fixture_out" >&2
  echo 'FAIL: old Import fixture rejected or aborted' >&2
  exit 1
fi
printf '%s\n' "$fixture_out"
space_id="$(printf '%s\n' "$fixture_out" | sed -n 's/^SPACE_ID=\([1-9][0-9]*\)$/\1/p')"
test -n "$space_id"
compose exec -T -e LF_UPGRADE_SPACE_ID="$space_id" nextcloud \
  php /tmp/legacy-import-schema.php

snapshot() {
  compose exec -T -e LF_UPGRADE_SPACE_ID="$space_id" -e LF_UPGRADE_PHASE="$1" nextcloud \
    php /tmp/upgrade-import-snapshot.php
}
if ! before="$(snapshot before)"; then
  echo 'FAIL: unable to capture before-upgrade snapshot' >&2
  exit 1
fi
if [ -z "$before" ]; then
  echo 'FAIL: snapshot returned no records (Nextcloud CLI bootstrap may have exited)' >&2
  exit 1
fi
echo "DIAGNOSTIC: pre-upgrade snapshot labels: $(printf '%s\n' "$before" | cut -d'|' -f1 | sort | uniq -c | tr '\n' ' ')"
test "$(printf '%s\n' "$before" | grep -c '^mapping|')" -eq 2
test "$(printf '%s\n' "$before" | grep -c '^audit|')" -eq 1
test "$(printf '%s\n' "$before" | grep -c '^balance|')" -eq 1
test "$(printf '%s\n' "$before" | grep -c '^contact|')" -eq 1
test "$(printf '%s\n' "$before" | grep -c '^account|')" -eq 1
echo 'PASS: seeded pre-migration Import schema, audit, source balance and references'

# The historical app code is absent from the runtime. Never uninstall it from an existing instance.
export LF_UPGRADE_CORE_SOURCE="$root"
compose up -d --no-deps --force-recreate nextcloud
# A previous occ run may have left maintenance mode set; occ upgrade refuses to start then.
compose exec -T --user www-data nextcloud php occ maintenance:mode --off || true
compose exec -T --user www-data nextcloud php occ upgrade
compose exec -T -e LF_SYNTHETIC_LEDGER_INDEX=yes nextcloud php \
  /var/www/html/custom_apps/librefinance/tests/ci/check-ledger-index.php

if ! after="$(snapshot after)"; then
  echo 'FAIL: unable to capture after-upgrade snapshot' >&2
  exit 1
fi
if [ "$before" != "$after" ]; then
  echo 'FAIL: changed source mappings, origin balance, audit or foreign reference' >&2
  diff -u <(printf '%s\n' "$before") <(printf '%s\n' "$after") || true
  exit 1
fi
echo 'PASS: exact old Import rows and referenced contacts/accounts survived core upgrade'

# New core API must read the already mapped records without old app enabled.
compose exec -T -e LF_UPGRADE_ACTION=verify \
  -e LF_TEST_USER_PASS="$LF_TEST_USER_PASS" \
  -e LF_UPGRADE_SPACE_ID="$space_id" \
  -e LF_BASE_URL="http://127.0.0.1/index.php/apps/librefinance/api" \
  nextcloud php /tmp/upgrade-import-seed.php

echo 'PASS: core import engine reads legacy rows without the retired app installed'
echo 'ALL CHECKS PASSED: 3 (source snapshot, exact upgrade comparison, core read)'
