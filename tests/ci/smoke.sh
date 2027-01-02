#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
set -euo pipefail

cd "$(dirname "$0")/../.."
project_root="$PWD"
source tests/ci/integration-shards.sh
LF_INTEGRATION_SHARD="${LF_INTEGRATION_SHARD:-all}"
lf_validate_integration_shard "$LF_INTEGRATION_SHARD" || exit 2
if [ "$LF_INTEGRATION_SHARD" != all ] && { [ "${LF_BROWSER_DEBUG_ONLY:-0}" = 1 ] || [ "${LF_RUN_PLAYWRIGHT:-0}" = 1 ]; }; then
  echo 'A named integration shard cannot run browser tests; use the browser or all mode' >&2
  exit 2
fi
# API-only labs do not require Node or frontend assets. Real browser runs do.
if [ "${LF_RUN_PLAYWRIGHT:-0}" = 1 ]; then
  for asset in js/main.js js/admin.js css/main.css css/admin.css; do
    if [ ! -s "$asset" ]; then
      echo "Missing $asset; run npm ci --include=dev and npm run build before browser tests" >&2
      exit 2
    fi
  done
  # GitHub Actions always requires the native localization proof. The official
  # phar is fetched from a pinned nextcloud/docker-ci commit into a private
  # disposable directory and its SHA-256 is verified before any use.
  l10n_tmp=''
  trap 'rm -rf "$l10n_tmp"' EXIT
  if [ "${GITHUB_ACTIONS:-}" = true ] && [ "${CI:-}" = true ]; then
    export LF_REQUIRE_NATIVE_L10N=1
    for tool in curl sha256sum; do
      if ! command -v "$tool" >/dev/null 2>&1; then
        echo "Native localization proof requires $tool on PATH" >&2
        exit 2
      fi
    done
    l10n_tmp="$(mktemp -d "${RUNNER_TEMP:-${TMPDIR:-/tmp}}/lf-translationtool.XXXXXX")"
    chmod 700 "$l10n_tmp"
    l10n_phar_commit=a823dbf56fa0837547825f3f188827da49aee767
    l10n_phar_sha256=667ca0a3d7ca8858f66f72007792d5bbab867dba6b1bb458d95ec7a74f17385f
    if ! curl --proto '=https' --tlsv1.2 -fsSL -o "$l10n_tmp/translationtool.phar" \
      "https://raw.githubusercontent.com/nextcloud/docker-ci/$l10n_phar_commit/translations/translationtool/translationtool.phar"; then
      echo "Could not download the official translationtool.phar (nextcloud/docker-ci $l10n_phar_commit)" >&2
      exit 2
    fi
    l10n_actual_sha256="$(sha256sum "$l10n_tmp/translationtool.phar" | cut -d' ' -f1)"
    if [ "$l10n_actual_sha256" != "$l10n_phar_sha256" ]; then
      echo "translationtool.phar checksum mismatch: expected $l10n_phar_sha256, got $l10n_actual_sha256" >&2
      exit 2
    fi
    export LIBREFINANCE_TRANSLATIONTOOL_PHAR="$l10n_tmp/translationtool.phar"
  fi
  # Required native localization proof: fail early instead of skipping.
  if [ "${LF_REQUIRE_NATIVE_L10N:-0}" = 1 ]; then
    if [ -z "${LIBREFINANCE_TRANSLATIONTOOL_PHAR:-}" ] || [ ! -f "$LIBREFINANCE_TRANSLATIONTOOL_PHAR" ]; then
      echo 'LF_REQUIRE_NATIVE_L10N=1 requires LIBREFINANCE_TRANSLATIONTOOL_PHAR to point to an existing translationtool.phar' >&2
      exit 2
    fi
    for tool in php git msgmerge msgfmt; do
      if ! command -v "$tool" >/dev/null 2>&1; then
        echo "LF_REQUIRE_NATIVE_L10N=1 requires $tool on PATH" >&2
        exit 2
      fi
    done
  fi
fi
# The matrix shares a mutable Nextcloud checkout and a single config directory.
# Running two smoke jobs against this checkout can corrupt each other's lab.
# Fail fast instead of resetting another process's synthetic database.
mkdir -p tests/ci/.runtime-config
if ! command -v flock >/dev/null 2>&1; then
  echo 'LibreFinance smoke requires flock (util-linux) for exclusive lab access' >&2
  exit 2
fi
exec 9>tests/ci/.runtime-config/.smoke.lock
if ! flock -n 9; then
  echo 'LibreFinance smoke already running in this checkout; no containers were touched' >&2
  exit 75
fi
# The lock alone cannot detect an interrupted run with a surviving container.
# Refuse before touching config, regardless of the previous shard or database.
lf_require_unused_config "$(realpath tests/ci/.runtime-config)" || exit 75
export LF_TEST_PASSWORD="$(openssl rand -hex 24)"
export LF_TEST_ADMIN_PASSWORD="$(openssl rand -hex 24)"
export LF_TEST_DB_ROOT_PASSWORD="$(openssl rand -hex 24)"
export LF_TEST_USER_PASS="$(openssl rand -hex 24)"
export LF_TEST_DATABASE="${LF_TEST_DATABASE:-pgsql}"
case "$LF_TEST_DATABASE" in
  pgsql|sqlite|mariadb|mysql) ;;
  *) echo 'Unsupported CI DB backend' >&2; exit 2 ;;
esac
export COMPOSE_PROJECT_NAME="lf-domains-${LF_TEST_DATABASE}"
# Named shards may run in parallel in different checkouts on the same host.
# Preserve the legacy local-all project name for existing preflight consumers.
if [ "$LF_INTEGRATION_SHARD" != all ]; then
  checkout_id="$(printf '%s' "$project_root" | sha256sum | cut -c1-12)"
  export COMPOSE_PROJECT_NAME="lf-domains-${LF_TEST_DATABASE}-${LF_INTEGRATION_SHARD}-${checkout_id}"
fi
export LF_WITH_EXTENSIONS=0
if [ -n "$(printenv LF_NFSE_SOURCE || true)" ]; then
  export LF_NFSE_SOURCE="$(realpath "$LF_NFSE_SOURCE")"
  test -f "$LF_NFSE_SOURCE/appinfo/info.xml"
  test -s "$LF_NFSE_SOURCE/js/main.js"
  export LF_WITH_EXTENSIONS=1
fi

export LF_WITH_SOURCE_EXTENSIONS=0
if [ -n "${LF_AKAUNTING_SOURCE:-}" ] || [ -n "${LF_SICOOB_SOURCE:-}" ]; then
  : "${LF_AKAUNTING_SOURCE:?Akaunting and Sicoob must be supplied together}"
  : "${LF_SICOOB_SOURCE:?Akaunting and Sicoob must be supplied together}"
  export LF_AKAUNTING_SOURCE="$(realpath "$LF_AKAUNTING_SOURCE")"
  export LF_SICOOB_SOURCE="$(realpath "$LF_SICOOB_SOURCE")"
  for module in "$LF_AKAUNTING_SOURCE" "$LF_SICOOB_SOURCE"; do
    test -s "$module/appinfo/info.xml"
    test -s "$module/tests/integration.php"
  done
  export LF_WITH_SOURCE_EXTENSIONS=1
fi

export LF_WITH_COOP_PRODUCTION=0
if [ -n "${LF_COOP_PRODUCTION_SOURCE:-}" ]; then
  export LF_COOP_PRODUCTION_SOURCE="$(realpath "$LF_COOP_PRODUCTION_SOURCE")"
  test -s "$LF_COOP_PRODUCTION_SOURCE/appinfo/info.xml"
  test -s "$LF_COOP_PRODUCTION_SOURCE/tests/integration.php"
  test -s "$LF_COOP_PRODUCTION_SOURCE/vendor/autoload.php"
  export LF_WITH_COOP_PRODUCTION=1
fi

export LF_NEXTCLOUD_SOURCE="${LF_NEXTCLOUD_SOURCE:-$project_root/.ci-nextcloud-server}"
if [ ! -f "$LF_NEXTCLOUD_SOURCE/version.php" ]; then
  git clone --depth 1 --branch master --recurse-submodules --shallow-submodules \
    https://github.com/nextcloud/server.git "$LF_NEXTCLOUD_SOURCE"
fi
if [ ! -f "$LF_NEXTCLOUD_SOURCE/3rdparty/autoload.php" ]; then
  git -C "$LF_NEXTCLOUD_SOURCE" submodule update --init --depth 1 3rdparty
fi
echo "Testing nextcloud/server pinned HEAD: $(git -C "$LF_NEXTCLOUD_SOURCE" rev-parse HEAD)"
grep -F '$OC_VersionString' "$LF_NEXTCLOUD_SOURCE/version.php"

mkdir -p "$LF_NEXTCLOUD_SOURCE/data" "$LF_NEXTCLOUD_SOURCE/custom_apps/librefinance" \
  "$LF_NEXTCLOUD_SOURCE/custom_apps/librefinance_fieldtest"
if [ "$LF_WITH_EXTENSIONS" = 1 ]; then
  mkdir -p "$LF_NEXTCLOUD_SOURCE/custom_apps/librefinance_nfse"
fi
if [ "$LF_WITH_SOURCE_EXTENSIONS" = 1 ]; then
  for module in akaunting sicoob; do
    mkdir -p "$LF_NEXTCLOUD_SOURCE/custom_apps/librefinance_$module"
    chmod 755 "$LF_NEXTCLOUD_SOURCE/custom_apps/librefinance_$module"
  done
fi
if [ "$LF_WITH_COOP_PRODUCTION" = 1 ]; then
  mkdir -p "$LF_NEXTCLOUD_SOURCE/custom_apps/librefinance_coop_production"
  chmod 755 "$LF_NEXTCLOUD_SOURCE/custom_apps/librefinance_coop_production"
fi
chmod 755 "$LF_NEXTCLOUD_SOURCE/custom_apps" "$LF_NEXTCLOUD_SOURCE/custom_apps/librefinance" \
  "$LF_NEXTCLOUD_SOURCE/custom_apps/librefinance_fieldtest"
mkdir -p tests/ci/.runtime-config
# A previous interrupted container may leave the bind-mounted config files
# owned by www-data or root. Fail before starting Docker, not during install.
if [ ! -w tests/ci/.runtime-config ]; then
  echo "Synthetic lab config directory is not writable; restore ownership before retry." >&2
  exit 2
fi
for target in config.sample.php .htaccess CAN_INSTALL; do
  if [ -e "tests/ci/.runtime-config/$target" ] && [ ! -w "tests/ci/.runtime-config/$target" ]; then
    echo "Synthetic lab config file is not writable: $target" >&2
    exit 2
  fi
done
cp "$LF_NEXTCLOUD_SOURCE/config/config.sample.php" \
   "$LF_NEXTCLOUD_SOURCE/config/.htaccess" \
   "$LF_NEXTCLOUD_SOURCE/config/CAN_INSTALL" tests/ci/.runtime-config/

compose() {
  local -a args=(-f tests/ci/compose.yml)
  if [ "$LF_WITH_EXTENSIONS" = 1 ]; then
    args+=(-f tests/ci/compose-extensions.yml)
  fi
  if [ "$LF_WITH_SOURCE_EXTENSIONS" = 1 ]; then
    args+=(-f tests/ci/compose-source-extensions.yml)
  fi
  if [ "$LF_WITH_COOP_PRODUCTION" = 1 ]; then
    args+=(-f tests/ci/compose-coop-production.yml)
  fi
  if [[ "$LF_TEST_DATABASE" = mariadb || "$LF_TEST_DATABASE" = mysql ]]; then
    docker compose --profile "$LF_TEST_DATABASE" "${args[@]}" "$@"
  else
    docker compose "${args[@]}" "$@"
  fi
}
cleanup() {
  rc=$?
  if [ "$rc" -ne 0 ]; then
    # Capture container state before destroying the disposable lab. A transient
    # connection refusal cannot be diagnosed from HTTP assertions alone.
    echo 'DIAGNOSTICS: disposable lab containers before cleanup'
    compose ps -a || true
    for service in nextcloud db mariadb mysql; do
      container_id="$(compose ps -q "$service" 2>/dev/null || true)"
      if [ -n "$container_id" ]; then
        docker inspect --format \
          'DIAGNOSTICS: {{.Name}} state={{.State.Status}} exit={{.State.ExitCode}} oom={{.State.OOMKilled}} restart={{.RestartCount}}' \
          "$container_id" || true
      fi
    done
    compose logs --tail 45 nextcloud db || true
    # Synthetic CI database only; preserve application exception diagnostics.
    compose exec -T nextcloud php -r '
      $f = "/var/www/html/data/nextcloud.log";
      if (is_file($f)) {
        foreach (array_slice(file($f), -8) as $line) {
          $e = json_decode($line, true);
          if (is_array($e)) {
            echo "NC-ERROR ", ($e["message"] ?? ""), " | ",
              ($e["exception"]["Exception"] ?? ""), ": ",
              ($e["exception"]["Message"] ?? ""), PHP_EOL;
            foreach (array_slice($e["exception"]["Trace"] ?? [], 0, 3) as $t) {
              echo "  at ", ($t["file"] ?? ""), ":", ($t["line"] ?? ""), PHP_EOL;
            }
          }
        }
      }
    ' || true
  fi
  # Nextcloud runs as www-data inside the container. Restore host ownership
  # before removing the only mutable CI config file on the checkout.
  compose exec -T --user root nextcloud chown -R "$(id -u):$(id -g)" /var/www/html/config || true
  if compose down --volumes --remove-orphans; then
    rm -f tests/ci/.runtime-config/config.php || true
  else
    echo 'Disposable lab teardown failed; configuration retained for safe recovery.' >&2
    if [ "$rc" -eq 0 ]; then rc=1; fi
  fi
  if [ -n "${l10n_tmp:-}" ]; then rm -rf "$l10n_tmp" || true; fi
  exit "$rc"
}
trap cleanup EXIT
rm -f tests/ci/.runtime-config/config.php

compose config --quiet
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
if [ "$LF_TEST_DATABASE" = "pgsql" ]; then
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

# MySQL and MariaDB both use Nextcloud's mysql driver. Confirm the real
# server family and transaction contract rather than trusting a lane label.
if [ "$LF_TEST_DATABASE" = mysql ]; then
  IFS=$'\t' read -r engine_version engine_isolation engine_binlog < <(compose exec -T -e MYSQL_PWD="$LF_TEST_PASSWORD" mysql mysql -u nextcloud -D nextcloud -N -B -e 'SELECT VERSION(), @@transaction_isolation, @@binlog_format')
  [[ "$engine_version" = 8.4.* && "$engine_isolation" = READ-COMMITTED && "$engine_binlog" = ROW ]]
  printf 'PASS: verified MySQL %s (%s, %s)\n' "$engine_version" "$engine_isolation" "$engine_binlog"
fi

# Source is read-only: register core and optional NFS-e without changing server checkout.
compose exec -T --user www-data nextcloud php -r '
require "/var/www/html/config/config.php";
$CONFIG["appstoreenabled"] = false;
$CONFIG["apps_paths"] = [
  ["path" => "/var/www/html/apps", "url" => "/apps", "writable" => false],
  ["path" => "/var/www/html/custom_apps", "url" => "/custom_apps", "writable" => true],
];
file_put_contents("/var/www/html/config/config.php", "<?php\n\$CONFIG = " . var_export($CONFIG, true) . ";\n");
'
# The spec must be distributed at the installed app root for API Viewer.
compose exec -T nextcloud php -r '
foreach (["openapi.json", "openapi-administration.json", "openapi-full.json"] as $file) {
    $path = "/var/www/html/custom_apps/librefinance/" . $file;
    $spec = json_decode((string)@file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    $title = str_replace(["openapi", ".json"], ["librefinance", ""], $file);
    if (!is_array($spec) || ($spec["openapi"] ?? "") !== "3.0.3"
        || ($spec["info"]["title"] ?? "") !== $title
        || empty($spec["paths"])
        || count(array_filter(array_keys($spec["paths"]),
            static fn(string $route): bool => !str_starts_with($route, "/index.php/apps/librefinance/api/"))) > 0) {
        throw new RuntimeException("Invalid application-root OpenAPI artifact: " . $file);
    }
}
echo "PASS: installed application-root OpenAPI is discoverable and valid\n";
'
compose exec -T --user www-data nextcloud php occ app:enable librefinance
discovery_output="$(compose exec -T nextcloud php /var/www/html/custom_apps/librefinance/tests/import/discovery-inventory.php)"
printf '%s\n' "$discovery_output"
grep -Eq '^ALL CHECKS PASSED: [1-9][0-9]*$' <<< "$discovery_output" || {
  echo 'FAIL: source discovery inventory assertions did not complete' >&2
  exit 1
}
interchange_output="$(compose exec -T nextcloud php /var/www/html/custom_apps/librefinance/tests/import/interchange-bundle.php)"
printf '%s\n' "$interchange_output"
grep -Eq '^ALL CHECKS PASSED: [1-9][0-9]*$' <<< "$interchange_output" || {
  echo 'FAIL: neutral interchange assertions did not complete' >&2
  exit 1
}
roundtrip_output="$(compose exec -T nextcloud php /var/www/html/custom_apps/librefinance/tests/import/interchange-roundtrip.php)"
printf '%s\n' "$roundtrip_output"
grep -Eq '^ALL CHECKS PASSED: [1-9][0-9]*$' <<< "$roundtrip_output" || {
  echo 'FAIL: historical interchange round-trip assertions did not complete' >&2
  exit 1
}
if [ "$LF_WITH_EXTENSIONS" = 1 ]; then
  compose exec -T --user www-data nextcloud php occ app:enable librefinance_nfse
  # Each app owns its OpenAPI. The installed core and optional app routes
  # are checked together by router:list against the route inventory below.
fi
# Nextcloud may detect newer appinfo versions after installation; complete
# schema/version migrations before browser access instead of exposing the
# "App update required" maintenance screen during functional tests.
compose exec -T --user www-data nextcloud php occ upgrade
compose exec -T -e LF_SYNTHETIC_LEDGER_INDEX=yes nextcloud php \
  /var/www/html/custom_apps/librefinance/tests/ci/check-ledger-index.php
# Synthetic DB-only SaaS schema check; no existing ledgers are modified.
compose exec -T -e LF_SYNTHETIC_SAAS_SCHEMA_CHECK=yes nextcloud php \
  /var/www/html/custom_apps/librefinance/tests/ci/check-saas-schema.php
# New policy tables use additive, non-backfilling and portable migrations.
compose exec -T -e LF_SYNTHETIC_SAAS_POLICY_SCHEMA=yes nextcloud php \
  /var/www/html/custom_apps/librefinance/tests/ci/check-saas-policy-schema.php
# All fixtures roll back and never infer legacy company ownership.
compose exec -T -e LF_SYNTHETIC_SAAS_WORKSPACE_SCHEMA=yes nextcloud php \
  /var/www/html/custom_apps/librefinance/tests/ci/check-saas-workspace-schema.php
# CAS revision survives revocation and is initialized without creating member grants.
compose exec -T -e LF_SYNTHETIC_SAAS_GRANT_SCHEMA=yes nextcloud php \
  /var/www/html/custom_apps/librefinance/tests/ci/check-saas-grant-revision-schema.php
# External grants are opt-in and must not copy any historical lf_members.
compose exec -T -e LF_SYNTHETIC_SAAS_EXTERNAL_SCHEMA=yes nextcloud php \
  /var/www/html/custom_apps/librefinance/tests/ci/check-saas-external-schema.php
# Assert the exact core and optional external route contracts against Nextcloud's real route resolver;
# linting attributes or checking only one successful URL is insufficient.
route_apps=(librefinance)
if [ "$LF_WITH_EXTENSIONS" = 1 ]; then
  route_apps+=(librefinance_nfse)
  nfse_version="$(python3 -c 'import sys,xml.etree.ElementTree as E; print(E.parse(sys.argv[1]).getroot().findtext("version"))' "$LF_NFSE_SOURCE/appinfo/info.xml")"
  case "$nfse_version" in
    0.3.*) export LF_NFSE_ROUTE_PROFILE=0.3 ;;
    *) unset LF_NFSE_ROUTE_PROFILE ;;
  esac
fi
compose exec -T --user www-data nextcloud php occ router:list "${route_apps[@]}" --index --output=json \
  | python3 tests/ci/check-route-contracts.py tests/ci/routes-expected.json "${route_apps[@]}"
compose exec -T --user www-data nextcloud php occ status | grep -E 'installed: true|versionstring:'
if [ -n "${LF_EXPECTED_NEXTCLOUD_MAJOR:-}" ]; then
  compose exec -T --user www-data nextcloud php occ status --output=json |
    python3 -c 'import json,sys; j=json.load(sys.stdin); assert j["installed"] and j["version"].split(".")[0]==sys.argv[1], "unexpected installed Nextcloud major"; print("PASS: verified actual Nextcloud",j["versionstring"])' "$LF_EXPECTED_NEXTCLOUD_MAJOR"
fi
if [ "$LF_TEST_DATABASE" = "pgsql" ]; then
  count="$(compose exec -T db psql -U nextcloud -d nextcloud -Atc \
    "SELECT COUNT(*) FROM pg_tables WHERE schemaname = 'public' AND LEFT(tablename, 6) = 'oc_lf_';" | tr -d '\r')"
elif [[ "$LF_TEST_DATABASE" = mariadb || "$LF_TEST_DATABASE" = mysql ]]; then
  count="$(compose exec -T -e MYSQL_PWD="$LF_TEST_PASSWORD" "$LF_TEST_DATABASE" \
    "$LF_TEST_DATABASE" -u nextcloud -D nextcloud -N -B -e \
    "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='nextcloud' AND LEFT(table_name, 6) = 'oc_lf_';" | tr -d '\r')"
else
  count="$(compose exec -T --user www-data nextcloud php -r '
    foreach (glob("/var/www/html/data/*.db") as $file) {
      $pdo = new PDO("sqlite:" . $file);
      $query = $pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type=? AND SUBSTR(name, 1, 6) = ?");
      $query->execute(["table", "oc_lf_"]);
      echo $query->fetchColumn();
    }
  ' | tr -d '\r')"
fi
if [ "$count" -ne 57 ]; then
  echo "FAIL: Expected 57 core tables including the calendar copies and the accrual tables; found $count" >&2
  exit 1
fi

# Imported provenance tables use the lfm_ physical prefix, not lf_.
# Verify the three durable origin tables independently in every engine.
if [ "$LF_TEST_DATABASE" = "pgsql" ]; then
  import_tables="$(compose exec -T db psql -U nextcloud -d nextcloud -Atc \
    "SELECT COUNT(*) FROM pg_tables WHERE schemaname='public' AND tablename IN ('oc_lfm_records','oc_lfm_audit','oc_lfm_liquid_origins');" | tr -d '\r')"
elif [[ "$LF_TEST_DATABASE" = mariadb || "$LF_TEST_DATABASE" = mysql ]]; then
  import_tables="$(compose exec -T -e MYSQL_PWD="$LF_TEST_PASSWORD" "$LF_TEST_DATABASE" \
    "$LF_TEST_DATABASE" -u nextcloud -D nextcloud -N -B -e \
    "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='nextcloud' AND table_name IN ('oc_lfm_records','oc_lfm_audit','oc_lfm_liquid_origins');" | tr -d '\r')"
else
  import_tables="$(compose exec -T --user www-data nextcloud php -r '
    foreach (glob("/var/www/html/data/*.db") as $file) {
      $pdo = new PDO("sqlite:" . $file);
      $q = $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='\''table'\'' AND name IN ('\''oc_lfm_records'\'','\''oc_lfm_audit'\'','\''oc_lfm_liquid_origins'\'')");
      echo $q->fetchColumn();
    }
  ' | tr -d '\r')"
fi
test "$import_tables" -eq 3
echo "PASS: Three core-owned source identity/audit/balance-snapshot import tables."

http_status="$(compose exec -T nextcloud curl -sS --max-time 12 -o /dev/null -w '%{http_code}' http://127.0.0.1/status.php)"
test "$http_status" = 200
echo "PASS: Pinned Nextcloud Server install, LibreFinance activation, core tables and HTTP 200."

# Real two-user authorization, accounting and concurrency checks on this exact pinned server checkout.
for test_user in lfmaintestA lfmaintestB; do
  compose exec -T -e OC_PASS="$LF_TEST_USER_PASS" --user www-data nextcloud \
    php occ user:add --password-from-env "$test_user"
done
compose exec -T --user www-data nextcloud php occ group:add lf_synth_finance_group
compose exec -T --user www-data nextcloud php occ group:adduser lf_synth_finance_group lfmaintestB
# Browser diagnostics can run independently for fast feedback on layout and
# CSRF. Official CI always runs full API+Behat+browser suites.
# Nextcloud CLI fatal handlers may exit successfully after a test abort. Require
# a real completion marker and no failure marker from every integration suite.
assert_integration_complete() {
  local script="$1"
  shift
  local output suite assertions
  suite="${script#/var/www/html/custom_apps/}"
  if [[ ! "$suite" =~ ^librefinance(_nfse|_coop_production)?/tests/[a-zA-Z0-9_/-]+\.php$ ]]; then
    echo "FAIL: unexpected integration suite $script" >&2
    exit 2
  fi
  printf 'LF_INTEGRATION_SUITE_START %s\n' "$suite"
  if ! output="$(compose exec -T "$@" -e LF_TEST_USER_PASS="$LF_TEST_USER_PASS" \
    -e LF_BASE_URL="${LF_SUITE_ORIGIN:-http://127.0.0.1}/index.php/apps/librefinance/api" nextcloud \
    ${LF_SUITE_CLOCK:+faketime "$LF_SUITE_CLOCK"} php "$script" 2>&1)"; then
    printf '%s\n' "$output" >&2
    echo "FAIL: PHP integration $script exited nonzero" >&2
    exit 1
  fi
  printf '%s\n' "$output"
  assertions="$(sed -n 's/^ALL CHECKS PASSED: \([1-9][0-9]*\)$/\1/p' <<< "$output")"
  if grep -Eq '^FAIL(ED)?([ :]|$)' <<< "$output" || [[ ! "$assertions" =~ ^[1-9][0-9]*$ ]]; then
    echo "FAIL: PHP integration $script had failed, missing or ambiguous assertions" >&2
    exit 1
  fi
  printf 'LF_INTEGRATION_SUITE_PASS %s %s\n' "$suite" "$assertions"
}

lf_run_declared_suites() {
  local declared
  for declared in $(lf_declared_suites "$1"); do
    assert_integration_complete "/var/www/html/custom_apps/librefinance/$declared"
  done
}

# Shards run on independent disposable installations. The default all mode
# retains the local/preflight full integration run and its original ordering.
lf_integration_core() {
  # Run native PHP integration suites inside the same Nextcloud PHP runtime.
  for script in basic personal-finance agenda-search-sort spaces advanced governance catalog contact-profile contact-merge contact-usage categories companies custom-fields module-fields list-preferences evidence-links field-studio-v3 ux-enhancements company-logo bank-identity payment-methods payee-destinations currency-rate-history fiscal-periods account-mappings account-templates fiscal-documents year-end-closing financial-statements module-toggle-race; do
    assert_integration_complete "/var/www/html/custom_apps/librefinance/tests/integration/$script.php"
  done
  lf_run_declared_suites core
  echo "PASS: Native PHP authorization, ledger, group access and concurrency tests on the pinned Nextcloud Server."
}

lf_integration_finance() {
  # banking.php already requires banking-provider-staging.php before its final
  # completion marker; calling the latter directly reruns the entire suite.
  for domain_test in banking banking-candidates banking-record banking-sync-checkpoints obligations invoicing payments payment-classification payment-reversals accrual-posting accrual-opening portal-payee-destinations; do
    assert_integration_complete "/var/www/html/custom_apps/librefinance/tests/integration/domains/$domain_test.php"
  done
  lf_run_declared_suites finance
  echo "PASS: Native banking, obligations, invoicing and payments integration suites."
}

lf_integration_reports_import() {
  for domain_test in reports-ageing reports-cash-flow reports-projected-cash-flow calendar-feeds reports-general-ledger reports-audit-inconsistencies reports-financial-summary reports-saved production-read-api module-tax-rules-read module-bill-write module-journal-write import; do
    assert_integration_complete "/var/www/html/custom_apps/librefinance/tests/integration/domains/$domain_test.php"
  done
  assert_integration_complete "/var/www/html/custom_apps/librefinance/tests/integration/domains/reports-cutover-reconciliation.php"
  assert_integration_complete "/var/www/html/custom_apps/librefinance/tests/integration/domains/staged-snapshot.php"
  assert_integration_complete "/var/www/html/custom_apps/librefinance/tests/integration/domains/staged-application.php"
  assert_integration_complete "/var/www/html/custom_apps/librefinance/tests/integration/domains/staged-commercial-application.php"
  assert_integration_complete "/var/www/html/custom_apps/librefinance/tests/integration/domains/cash-basis-posting.php"
  assert_integration_complete "/var/www/html/custom_apps/librefinance/tests/ci/check-statement-id-equivalence.php" -e LF_SYNTHETIC_STATEMENT_IDS=yes
  assert_integration_complete "/var/www/html/custom_apps/librefinance/tests/ci/check-ledger-budget.php" --user www-data -e LF_SYNTHETIC_LEDGER_BUDGET=yes
  lf_run_declared_suites reports-import
  echo "PASS: Native reporting and core-import integration suites."
}

assert_saas_policy_complete() {
  local output
  if ! output="$(compose exec -T -e LF_SYNTHETIC_SAAS_POLICY=yes \
    -e LF_TEST_ADMIN_PASSWORD="$LF_TEST_ADMIN_PASSWORD" \
    -e LF_TEST_USER_PASS="$LF_TEST_USER_PASS" \
    -e LF_BASE_URL="http://127.0.0.1/index.php/apps/librefinance/api" nextcloud \
    php /var/www/html/custom_apps/librefinance/tests/integration/saas-policy.php "$@" 2>&1)"; then
    printf '%s\n' "$output" >&2
    echo 'FAIL: synthetic SaaS policy suite exited nonzero' >&2
    exit 1
  fi
  printf '%s\n' "$output"
  if grep -Eq '^FAIL([ :]|$)' <<< "$output" \
    || ! grep -Eq '^ALL CHECKS PASSED: [1-9][0-9]*$' <<< "$output"; then
    echo 'FAIL: synthetic SaaS policy assertions did not complete' >&2
    exit 1
  fi
}
lf_integration_governance() {
  # Check the instance store before other suites advance its policy revisions.
  assert_saas_policy_complete

  # This is a disposable CI lab only. Exercise the real instance-admin -> group
  # delegation -> concurrent provisioning -> revocation lifecycle, then restore
  # the initial instance governance toggle. No live data or identities.
  saas_output="$(compose exec -T -e LF_SYNTHETIC_SAAS_LIFECYCLE=yes \
    -e LF_TEST_ADMIN_PASSWORD="$LF_TEST_ADMIN_PASSWORD" \
    -e LF_TEST_USER_PASS="$LF_TEST_USER_PASS" \
    -e LF_BASE_URL="http://127.0.0.1/index.php/apps/librefinance/api" nextcloud \
    php /var/www/html/custom_apps/librefinance/tests/integration/saas-lifecycle.php)"
  printf '%s\n' "$saas_output"
  grep -Eq '^ALL CHECKS PASSED: [1-9][0-9]*$' <<< "$saas_output" || {
    echo 'FAIL: SaaS admin lifecycle assertions did not complete' >&2
    exit 1
  }

  # Two environments, two financial owners, no group-wide grants.
  # These groups are created only on the disposable test installation.
  for saas_group in lf_synth_saas_A lf_synth_saas_B; do
    compose exec -T --user www-data nextcloud php occ group:add "$saas_group"
  done
  compose exec -T --user www-data nextcloud php occ group:adduser lf_synth_saas_A lfmaintestA
  compose exec -T --user www-data nextcloud php occ group:adduser lf_synth_saas_A lfmaintestB
  compose exec -T --user www-data nextcloud php occ group:adduser lf_synth_saas_B lfmaintestB
  compose exec -T --user www-data nextcloud php occ group:adduser lf_synth_saas_B lfmaintestA
  if ! saas_access_output="$(compose exec -T -e LF_SYNTHETIC_SAAS_ACCESS=yes \
    -e LF_WITH_EXTENSIONS="$LF_WITH_EXTENSIONS" \
    -e LF_TEST_ADMIN_PASSWORD="$LF_TEST_ADMIN_PASSWORD" \
    -e LF_TEST_USER_PASS="$LF_TEST_USER_PASS" \
    -e LF_BASE_URL="http://127.0.0.1/index.php/apps/librefinance/api" nextcloud \
    php /var/www/html/custom_apps/librefinance/tests/integration/saas-access.php 2>&1)"; then
    printf '%s\n' "$saas_access_output" >&2
    echo 'FAIL: synthetic SaaS financial isolation suite exited nonzero' >&2
    exit 1
  fi
  printf '%s\n' "$saas_access_output"
  grep -Eq '^ALL CHECKS PASSED: [1-9][0-9]*$' <<< "$saas_access_output" || {
    echo 'FAIL: SaaS financial isolation did not complete' >&2
    exit 1
  }

  # Only this disposable lab may delete a Nextcloud group. The real public
  # GroupDeletedEvent must suspend its tenant, revoke legacy grants/delegates,
  # and preserve the independently-owned accounting ledger on GID reuse.
  if ! saas_delete_output="$(compose exec -T \
    -e LF_SYNTHETIC_SAAS_GROUP_DELETE=yes \
    -e LF_BASE_URL="http://127.0.0.1/index.php/apps/librefinance/api" nextcloud \
    php /var/www/html/custom_apps/librefinance/tests/integration/saas-group-delete.php 2>&1)"; then
    printf '%s\n' "$saas_delete_output" >&2
    echo 'FAIL: synthetic SaaS group deletion suite exited nonzero' >&2
    exit 1
  fi
  printf '%s\n' "$saas_delete_output"
  grep -Eq '^ALL CHECKS PASSED: [1-9][0-9]*$' <<< "$saas_delete_output" || {
    echo 'FAIL: SaaS deletion/rebinding assertions did not complete' >&2
    exit 1
  }

  # Exercise the public Nextcloud ISubAdmin contract and current membership.
  if ! native_subadmin_output="$(compose exec -T \
    -e LF_SYNTHETIC_SAAS_NATIVE_SUBADMIN=yes \
    -e LF_WITH_EXTENSIONS="$LF_WITH_EXTENSIONS" \
    -e LF_TEST_USER_PASS="$LF_TEST_USER_PASS" \
    -e LF_BASE_URL="http://127.0.0.1/index.php/apps/librefinance/api" nextcloud \
    php /var/www/html/custom_apps/librefinance/tests/integration/saas-native-subadmin.php 2>&1)"; then
    printf '%s\n' "$native_subadmin_output" >&2
    exit 1
  fi
  printf '%s\n' "$native_subadmin_output"
  grep -Eq '^ALL CHECKS PASSED: [1-9][0-9]*$' <<< "$native_subadmin_output" || {
    echo 'FAIL: native SaaS subadmin assertions did not complete' >&2
    exit 1
  }

  assert_integration_complete /var/www/html/custom_apps/librefinance/tests/integration/saas-image-responses.php \
    -e LF_SYNTHETIC_SAAS_IMAGES=yes

  if [ "${LF_RUN_BEHAT:-1}" = 1 ]; then
    test -x tests/behat/vendor/bin/behat || {
      echo "Behat dependencies missing. Run composer install in tests/behat before the smoke suite." >&2
      exit 2
    }
    local behat_shard
    for behat_shard in 1/2 2/2; do
      echo "Running real Behat API scenarios, shard $behat_shard"
      compose exec -T -e LF_TEST_USER_PASS="$LF_TEST_USER_PASS" \
        -e LF_BASE_URL="http://127.0.0.1/index.php/apps/librefinance/api" nextcloud \
        sh /var/www/html/custom_apps/librefinance/tests/behat/run-shards.sh "$behat_shard"
    done
    echo "PASS: Both Behat API shards completed, without skipped scenarios."
  fi
  if [ "$LF_WITH_EXTENSIONS" = 1 ]; then
    for script in account-deletion account-deletion-race modules mcp-ai; do
      assert_integration_complete "/var/www/html/custom_apps/librefinance/tests/integration/$script.php"
    done
    assert_integration_complete /var/www/html/custom_apps/librefinance_nfse/tests/integration.php
    echo "PASS: Independently installed NFS-e draft app passed its PHP suite."
  fi
  if [ "$LF_WITH_SOURCE_EXTENSIONS" = 1 ]; then
    for module in akaunting sicoob; do
      app="librefinance_$module"
      for phase in enabled disabled; do
        if [ "$phase" = enabled ]; then
          compose exec -T --user www-data nextcloud php occ app:enable "$app"
        else
          compose exec -T --user www-data nextcloud php occ app:disable "$app"
        fi
        output="$(compose exec -T nextcloud php "/var/www/html/custom_apps/$app/tests/integration.php" "$phase" 2>&1)"
        printf '%s\n' "$output"
        grep -Eq '^ALL CHECKS PASSED: [1-9][0-9]*$' <<< "$output"
        if grep -Eq '^FAIL(ED)?([ :]|$)' <<< "$output"; then exit 1; fi
        echo "PASS: $app $phase on installed Nextcloud"
      done
    done
  fi
  if [ "$LF_WITH_COOP_PRODUCTION" = 1 ]; then
    compose exec -T --user www-data nextcloud php occ app:enable librefinance_coop_production
    # The fixtures of the pinned module belong to the tax year of 2026, and it rightly refuses to
    # publish them in another one. Its suite therefore runs in that year, against a server of its
    # own; every other suite keeps the real clock.
    local LF_SUITE_CLOCK='2026-12-21 12:00:00' LF_SUITE_ORIGIN=http://127.0.0.1:8099
    compose exec -d --user www-data -e PHP_CLI_SERVER_WORKERS=4 nextcloud \
      faketime "$LF_SUITE_CLOCK" php -S 127.0.0.1:8099 -t /var/www/html
    compose exec -T nextcloud curl --fail --silent --show-error --output /dev/null \
      --retry 20 --retry-delay 1 --retry-connrefused "$LF_SUITE_ORIGIN/status.php"
    assert_integration_complete /var/www/html/custom_apps/librefinance_coop_production/tests/integration.php
    unset LF_SUITE_CLOCK LF_SUITE_ORIGIN
    # Leave the later policy suites with the same enabled apps as before.
    compose exec -T --user www-data nextcloud php occ app:disable librefinance_coop_production
    echo "PASS: Independently installed cooperative production app passed its PHP suite."
  fi
  # This suite advances the instance sharing revision. Run it after suites that
  # rely on an untouched sharing policy or exact fixture revisions.
  assert_saas_policy_complete --provenance
  # This regression restores the effective instance banking policy, but policy
  # revisions are monotonic. Run it only after all suites relying on fresh
  # instance policy revisions; never reset revision history to isolate tests.
  if [ "$LF_TEST_DATABASE" = mariadb ]; then
    assert_integration_complete "/var/www/html/custom_apps/librefinance/tests/ci/check-bank-preview-policy-race.php" \
      -e LF_SYNTHETIC_BANK_POLICY_RACE=yes -e LF_TEST_ADMIN_PASSWORD="$LF_TEST_ADMIN_PASSWORD"
  fi
}

if [ "${LF_BROWSER_DEBUG_ONLY:-0}" != 1 ]; then
  lf_run_integration_shards "$LF_INTEGRATION_SHARD"
else
  echo "SKIPPED: Native PHP and Behat suites, browser-only local diagnostics explicitly requested."
fi

if [ "${LF_RUN_PLAYWRIGHT:-0}" = 1 ]; then
  # Browser-only shards skip PHP suites; create a real suspended tenant
  # through the disposable Nextcloud admin API, not an HTTP fixture mock.
  if [ "${LF_BROWSER_DEBUG_ONLY:-0}" = 1 ]; then
    saas_browser_fixture="$(compose exec -T -e LF_SYNTHETIC_SAAS_LIFECYCLE=yes \
      -e LF_TEST_ADMIN_PASSWORD="$LF_TEST_ADMIN_PASSWORD" \
      -e LF_TEST_USER_PASS="$LF_TEST_USER_PASS" \
      -e LF_BASE_URL="http://127.0.0.1/index.php/apps/librefinance/api" nextcloud \
      php /var/www/html/custom_apps/librefinance/tests/integration/saas-lifecycle.php)"
    printf '%s\n' "$saas_browser_fixture"
    grep -Eq '^ALL CHECKS PASSED: [1-9][0-9]*$' <<< "$saas_browser_fixture" || {
      echo 'FAIL: real SaaS browser fixture did not complete' >&2
      exit 1
    }
  fi
  # Existing Portuguese-language acceptance cases declare their locale;
  # the localization case separately requests the English fallback.
  for test_user in lfmaintestA lfmaintestB synthetictestadmin; do
    compose exec -T --user www-data nextcloud php occ user:setting "$test_user" core lang pt_BR
    compose exec -T --user www-data nextcloud php occ user:setting "$test_user" core locale pt_BR
  done
  # Only synthetic browser identity A: discover the already-suspended SaaS
  # group after the finance and authorization suites have finished.
  # Group eligibility is not a financial grant or workspace membership.
  compose exec -T --user www-data nextcloud php occ group:adduser lf_synth_finance_group lfmaintestA
  # Independent real SaaS browser fixtures. The test enables governance only
  # during its own scenario and restores it in finally. These groups exist
  # only inside the fresh disposable installation, never a live instance.
  for browser_group in lf_synth_browser_A lf_synth_browser_B; do
    compose exec -T --user www-data nextcloud php occ group:add "$browser_group"
    compose exec -T --user www-data nextcloud php occ group:adduser "$browser_group" lfmaintestA
    compose exec -T --user www-data nextcloud php occ group:adduser "$browser_group" lfmaintestB
  done
  test -x node_modules/.bin/playwright || {
    echo "Missing Playwright dependency: run npm ci --include=dev" >&2
    exit 2
  }
  endpoint="$(compose port nextcloud 80)"
  port="${endpoint##*:}"
  case "$port" in
    ''|*[!0-9]*) echo "Invalid local browser test port" >&2; exit 2 ;;
  esac
  compose exec -T --user www-data nextcloud php occ config:system:set trusted_domains 1 \
    --value="127.0.0.1:$port" >/dev/null
  if [ -n "${LF_PLAYWRIGHT_SHARD:-}" ]; then
    case "$LF_PLAYWRIGHT_SHARD" in
      [1-9]/[1-9]) ;;
      *) echo 'Invalid LF_PLAYWRIGHT_SHARD; expected N/M such as 1/3' >&2; exit 2 ;;
    esac
    shards="$LF_PLAYWRIGHT_SHARD"
  else
    shards="1/2 2/2"
  fi
  extra_args=()
  if [ "${LF_E2E_CORE_ONLY:-0}" = 1 ]; then
    # The extension integration test requires separately installed apps.
    extra_args=(--grep-invert @extensions)
  fi
  # Optional focused local E2E selection. CI leaves it unset to test all paths.
  if [ -n "${LF_E2E_GREP:-}" ]; then
    if [ "${LF_REQUIRE_NATIVE_L10N:-0}" = 1 ]; then
      # A grep filter could deselect the native tests and let required mode pass unproven.
      echo 'LF_REQUIRE_NATIVE_L10N=1 cannot be combined with LF_E2E_GREP; unset LF_E2E_GREP so the native proof always runs' >&2
      exit 2
    fi
    extra_args+=(--grep "$LF_E2E_GREP")
  fi
  # Verifies the two serial native tests from the Playwright JSON report of one
  # shard. Prints LF_BROWSER_RESULT lines with exact path, line, nested title
  # and status; exits 1 when a scheduled native test did not pass and prints
  # the number of native tests seen as the last output line prefix LF_NATIVE_SEEN.
  verify_native_l10n() {
    node - "$1" <<'NODE'
const fs = require('fs')
const report = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'))
const results = []
const walk = (suite, titles) => {
  const path = suite.title && suite.title !== suite.file ? [...titles, suite.title] : titles
  for (const spec of suite.specs || []) {
    if (!/localization-shell\.spec\.mjs$/.test(spec.file || suite.file || '')) continue
    const full = [...path, spec.title]
    if (!full.includes('native translation extraction workflow')) continue
    const test = (spec.tests || [])[0] || {}
    const last = (test.results || []).slice(-1)[0]
    results.push({
      path: spec.file || suite.file, line: spec.line, title: full.join(' > '),
      status: last ? last.status : (test.status === 'skipped' ? 'skipped' : 'unknown'),
    })
  }
  for (const child of suite.suites || []) walk(child, path)
}
for (const suite of report.suites || []) walk(suite, [])
let bad = false
for (const r of results) {
  console.log('LF_BROWSER_RESULT ' + JSON.stringify(r))
  if (r.status !== 'passed') bad = true
}
console.log('LF_NATIVE_SEEN ' + results.length)
process.exit(bad ? 1 : 0)
NODE
  }
  native_seen=0
  for shard in $shards; do
    echo "Running real Chromium Playwright shard $shard (synthetic test users)"
    report_file="tests/e2e-results-${shard/\//-}.json"
    rm -f "$report_file"
    pw_rc=0
    LF_E2E_URL="http://127.0.0.1:$port" LF_TEST_USER_PASS="$LF_TEST_USER_PASS" \
      LIBREFINANCE_TRANSLATIONTOOL_PHAR="${LIBREFINANCE_TRANSLATIONTOOL_PHAR:-}" \
      LF_REQUIRE_NATIVE_L10N="${LF_REQUIRE_NATIVE_L10N:-0}" \
      LF_SYNTHETIC_SAAS_BROWSER=yes LF_E2E_SHARD="${shard/\//-}" npx playwright test --shard="$shard" "${extra_args[@]}" || pw_rc=$?
    # Verify native results even when Playwright failed, so a failed shard still
    # reports exact LF_BROWSER_RESULT records; then fail if either step failed.
    if [ "${LF_REQUIRE_NATIVE_L10N:-0}" = 1 ]; then
      if [ ! -s "$report_file" ]; then
        echo "Missing Playwright JSON report $report_file; native localization proof unavailable" >&2
        exit 1
      fi
      native_out="$(verify_native_l10n "$report_file")" || {
        printf '%s\n' "$native_out" | grep '^LF_BROWSER_RESULT' || true
        echo "A scheduled native localization test did not pass in shard $shard" >&2
        exit 1
      }
      printf '%s\n' "$native_out" | grep '^LF_BROWSER_RESULT' || true
      seen="$(printf '%s\n' "$native_out" | sed -n 's/^LF_NATIVE_SEEN //p')"
      if [ "$seen" != 0 ] && [ "$seen" != 2 ]; then
        echo "Expected both serial native localization tests in shard $shard, saw $seen" >&2
        exit 1
      fi
      native_seen=$((native_seen + seen))
    fi
    if [ "$pw_rc" -ne 0 ]; then
      echo "Playwright shard $shard failed with exit status $pw_rc" >&2
      exit "$pw_rc"
    fi
  done
  if [ "${LF_REQUIRE_NATIVE_L10N:-0}" = 1 ] && [ -z "${LF_PLAYWRIGHT_SHARD:-}" ] && [ "$native_seen" != 2 ]; then
    echo "Native localization tests did not run exactly once across all shards (saw $native_seen)" >&2
    exit 1
  fi
  echo "PASS: Chromium Playwright shards completed."
fi
