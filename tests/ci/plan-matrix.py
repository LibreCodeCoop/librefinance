#!/usr/bin/env python3
# SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Choose which integration combinations a CI run executes (docs/TESTING.md).

Usage: plan-matrix.py EVENT [CHANGED_FILES]

CHANGED_FILES has one JSON object per line, as returned by the GitHub API for a
pull request: filename, previous_filename and patch. Every event other than
pull_request runs the full set. Writes the matrices to $GITHUB_OUTPUT and the
list of combinations that do not run to $GITHUB_STEP_SUMMARY.
"""

import json
import os
import re
import sys

SHARDS = ["core", "finance", "reports-import", "governance"]
NEXTCLOUD = [35, 36]
DATABASES = ["pgsql", "sqlite", "mariadb", "mysql"]
BROWSER_SHARDS = ["1/3", "2/3", "3/3"]

FULL = {
    "integrated": [{"shard": s, "nextcloud": n, "database": d} for d in DATABASES for n in NEXTCLOUD for s in SHARDS],
    "core-only": [{"shard": s, "nextcloud": n} for n in NEXTCLOUD for s in SHARDS],
    "upgrade-import": [{"nextcloud": n, "database": d} for d in DATABASES for n in NEXTCLOUD],
    "browser": [{"nextcloud": n, "shard": s} for n in NEXTCLOUD for s in BROWSER_SHARDS],
}
# Every shard on PostgreSQL, MariaDB and (without the optional apps) SQLite, and both Nextcloud versions.
REDUCED = {
    "integrated": [c for c in FULL["integrated"] if (c["nextcloud"], c["database"]) in ((36, "pgsql"), (35, "mariadb"))],
    "core-only": [c for c in FULL["core-only"] if c["nextcloud"] == 36],
    "upgrade-import": [c for c in FULL["upgrade-import"]
                       if (c["nextcloud"], c["database"]) in ((36, "pgsql"), (36, "sqlite"), (35, "mariadb"))],
    "browser": [c for c in FULL["browser"] if c["nextcloud"] == 36],
}
SETS = {"full": FULL, "reduced": REDUCED, "docs": {job: [] for job in FULL}}

DOCS = re.compile(r"^docs/|\.md$")
# The expected route list changes with every new endpoint: it is data, not CI.
ROUTE_DATA = re.compile(r"^tests/ci/routes-[\w.-]+\.json$")
FULL_PATHS = re.compile(r"^(?:lib/Migration/|tests/ci/|\.github/)")
# Code whose behaviour depends on the database: engine checks, raw SQL and locks.
DATABASE_CODE = re.compile(r"getDatabaseProvider|getDatabasePlatform|\bPLATFORM_|createFunction\(|->prepare\("
                           r"|execute(?:Query|Statement)\(\s*(?:[^)\s]|$)|\*PREFIX\*|FOR UPDATE", re.M)
# The API lists at most this many files, so a longer list may be incomplete.
API_FILE_LIMIT = 3000


def choose(event, files):
    """Return (set name, reason)."""
    if event != "pull_request":
        return "full", f"every {event} run uses the full set"
    if not files or len(files) >= API_FILE_LIMIT:
        return "full", "the list of changed files is empty or incomplete"
    names = [name for f in files for name in (f["filename"], f.get("previous_filename")) if name]
    if all(DOCS.search(name) for name in names):
        return "docs", "only documentation changed"
    for name in names:
        if FULL_PATHS.search(name) and not ROUTE_DATA.search(name):
            return "full", f"{name} changes a migration or the CI"
    for f in files:
        if not f["filename"].startswith("lib/"):
            continue
        # GitHub leaves out the patch of a very large change; a pure rename has no changed lines.
        if f.get("patch") is None and f.get("changes", 1) > 0:
            return "full", f"the change to {f['filename']} is too large to inspect"
        changed = "\n".join(line[1:] for line in (f.get("patch") or "").split("\n") if line[:1] in ("+", "-"))
        if DATABASE_CODE.search(changed):
            return "full", f"{f['filename']} changes database-specific code"
    return "reduced", "pull request without migration, database-specific or CI changes"


def label(job, cell):
    return " / ".join([job, f"Nextcloud {cell['nextcloud']}",
                       *(str(cell[key]) for key in ("shard", "database") if key in cell)])


def main(argv):
    event = argv[1]
    files = []
    if len(argv) > 2:
        with open(argv[2], encoding="utf-8") as stream:
            files = [json.loads(line) for line in stream if line.strip()]
    name, reason = choose(event, files)
    selected = SETS[name]
    missing = [label(job, cell) for job in FULL for cell in FULL[job] if cell not in selected[job]]
    total = sum(len(cells) for cells in FULL.values())
    with open(os.environ["GITHUB_OUTPUT"], "a", encoding="utf-8") as output:
        output.write(f"set={name}\n")
        for job, cells in selected.items():
            output.write(f"{job}={json.dumps(cells)}\n")
    with open(os.environ["GITHUB_STEP_SUMMARY"], "a", encoding="utf-8") as summary:
        summary.write(f"## Integration set: {name}\n\nReason: {reason}.\n\n"
                      f"{total - len(missing)} of {total} combinations run.\n")
        if missing:
            summary.write("\n### Not run, so not proven by this result\n\n" + "".join(f"- {item}\n" for item in missing))
    print(f"{name}: {reason}")
    if missing:
        print(f"::notice title=Integration set: {name}::{len(missing)} of {total} combinations were NOT run ({reason}). "
              "They are listed in the run summary.")


if __name__ == "__main__":
    main(sys.argv)
