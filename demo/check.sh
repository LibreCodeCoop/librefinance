#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
# Proves, before the demo opens, that it is closed to the outside and that visitors are apart.
# It talks to Nextcloud from inside its container, because the proxy is still closed.
set -euo pipefail
cd "$(dirname "$0")"
export LF_APP_DIR="${LF_APP_DIR:-.}" DEMO_DB_PASSWORD="${DEMO_DB_PASSWORD:-x}" DEMO_ADMIN_PASSWORD="${DEMO_ADMIN_PASSWORD:-x}" DEMO_ADMIN_USER="${DEMO_ADMIN_USER:-x}"
docker compose exec -T --user www-data web bash -s <<'INSIDE'
set -euo pipefail
base=http://127.0.0.1/index.php/apps
work="$(mktemp -d)"; trap 'rm -rf "$work"' EXIT
pass() { echo "PASS $1"; }
fail() { echo "FAIL $1" >&2; exit 1; }

for target in https://1.1.1.1 https://9.9.9.9 https://nextcloud.com; do
  if curl --silent --max-time 4 --output /dev/null "$target"; then fail "the server reached $target"; fi
done
pass 'no connection to the outside'

visit() { # cookie jar
  curl --silent --fail --cookie-jar "$1" --cookie "$1" --output "$work/start.html" "$base/librefinance_demo/"
  grep -q 'Não digite dados reais' "$work/start.html" || fail 'the start page has no notice'
  local token
  token="$(grep -o 'name="requesttoken" value="[^"]*"' "$work/start.html" | sed 's/.*value="//; s/"$//')"
  curl --silent --cookie-jar "$1" --cookie "$1" --output "$work/answer.html" --write-out '%{http_code}' \
    --data-urlencode "requesttoken=$token" "$base/librefinance_demo/start"
}
get() { curl --silent --cookie "$1" --header 'OCS-APIRequest: true' --header 'Accept: application/json' "${@:2}"; }

for visitor in a b; do [ "$(visit "$work/$visitor")" = 303 ] || fail "visitor $visitor could not start"; done
ids() { php -r '$v = json_decode(stream_get_contents(STDIN), true); echo implode(" ", array_column($v["spaces"] ?? [], "id"));'; }
a="$(get "$work/a" "$base/librefinance/api/spaces" | ids)"; b="$(get "$work/b" "$base/librefinance/api/spaces" | ids)"
[ "$(wc -w <<< "$a")" = 3 ] && [ "$(wc -w <<< "$b")" = 3 ] || fail "three example workspaces each: [$a] [$b]"
pass 'each visitor has three example workspaces'
for id in $a; do
  [[ " $b " != *" $id "* ]] || fail 'a workspace is shared'
  for path in accounts contacts journals members; do
    [ "$(get "$work/b" --output /dev/null --write-out '%{http_code}' "$base/librefinance/api/spaces/$id/$path")" = 404 ] \
      || fail "another visitor reads $path of workspace $id"
    [ "$(get "$work/a" --output /dev/null --write-out '%{http_code}' "$base/librefinance/api/spaces/$id/$path")" = 200 ] \
      || fail "the owner cannot read $path"
  done
done
pass 'a visitor cannot open the workspaces of another'
get "$work/a" "$base/librefinance/" | grep -q 'librefinance_demo/js/notice' || fail 'the screens have no notice'
pass 'the notice is on the screens'
[ "$(curl --silent --output /dev/null --write-out '%{http_code}' "$base/librefinance_demo/ready")" = 503 ] || fail 'the demo opened before the checks'
pass 'the demo is still closed'
cd /var/www/html
for user in $(php occ user:list --output json | php -r 'echo implode(" ", array_filter(array_keys(json_decode(stream_get_contents(STDIN), true)), static fn ($u) => str_starts_with((string)$u, "demo-")));'); do
  php occ user:delete "$user" >/dev/null
done
INSIDE
