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
