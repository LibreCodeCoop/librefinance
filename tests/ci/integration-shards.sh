#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
# SPDX-License-Identifier: AGPL-3.0-or-later

# Keep the full and matrix execution paths on the same dispatcher. Each CI
# job must have its own installation; never run these groups concurrently
# against one mutable Nextcloud instance or Docker Compose project.
lf_integration_shards=(core finance reports-import governance)

lf_validate_integration_shard() {
  local requested="$1" shard
  if [ "$requested" = all ]; then
    return 0
  fi
  for shard in "${lf_integration_shards[@]}"; do
    if [ "$requested" = "$shard" ]; then
      return 0
    fi
  done
  printf 'Unknown integration shard: %s\n' "$requested" >&2
  return 2
}

lf_run_integration_shards() {
  local requested="$1" shard
  lf_validate_integration_shard "$requested" || return 2
  for shard in "${lf_integration_shards[@]}"; do
    if [ "$requested" != all ] && [ "$requested" != "$shard" ]; then
      continue
    fi
    printf 'LF_INTEGRATION_SHARD_START %s\n' "$shard"
    "lf_integration_${shard//-/_}"
    printf 'LF_INTEGRATION_SHARD_PASS %s\n' "$shard"
    if [ "$requested" = all ] && [ "$shard" = reports-import ]; then
      echo "PASS: Native banking, obligations, invoicing, reporting and core-import integration suites."
    fi
  done
}

# A suite outside the fixed lists of smoke.sh names its shard on a line of its
# own file: `// LF-CI-Shard: finance`. Pull requests that add suites then do not
# all change the same line. test-integration-shards.py requires every suite to
# be in exactly one place.
lf_declared_suites() {
  grep -lxF "// LF-CI-Shard: $1" tests/integration/*.php tests/integration/domains/*.php | LC_ALL=C sort || true
}

# An exited shell may have left a running or stopped Compose container with
# this writable bind mount. A different shard must never reset its config.
lf_require_unused_config() {
  local target="$1" containers id mounts source
  if ! containers="$(docker ps -aq)"; then
    echo 'Cannot determine disposable lab config ownership' >&2
    return 1
  fi
  for id in $containers; do
    if ! mounts="$(docker inspect --format '{{range .Mounts}}{{if .RW}}{{println .Source}}{{end}}{{end}}' "$id")"; then
      echo 'Cannot inspect disposable lab config ownership' >&2
      return 1
    fi
    while IFS= read -r source; do
      if [ "$source" = "$target" ]; then
        echo "Existing container $id owns the writable lab config; remove its verified disposable project before retry." >&2
        return 1
      fi
    done <<< "$mounts"
  done
}
