#!/usr/bin/env python3
# SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
# SPDX-License-Identifier: AGPL-3.0-or-later

import importlib.util
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest

SCRIPT = Path(__file__).with_name("plan-matrix.py")
spec = importlib.util.spec_from_file_location("plan_matrix", SCRIPT)
plan = importlib.util.module_from_spec(spec)
spec.loader.exec_module(plan)
SHARDS = {"core", "finance", "reports-import", "governance"}


def change(name, patch="@@ -1 +1 @@\n-old\n+new", **more):
    return {"filename": name, "previous_filename": None, "changes": 2, "patch": patch, **more}


class PlanMatrixTest(unittest.TestCase):
    def choose(self, *files, event="pull_request"):
        return plan.choose(event, list(files))[0]

    def test_full_set_is_every_supported_combination(self):
        size = {job: len({json.dumps(c, sort_keys=True) for c in cells}) for job, cells in plan.FULL.items()}
        self.assertEqual(size, {"integrated": 4 * 2 * 4, "core-only": 4 * 2, "upgrade-import": 2 * 4, "browser": 2 * 3})
        self.assertEqual({c["shard"] for c in plan.FULL["integrated"]}, SHARDS)
        self.assertEqual({c["database"] for c in plan.FULL["integrated"]}, {"pgsql", "sqlite", "mariadb", "mysql"})

    def test_reduced_set_keeps_every_shard_on_three_databases_and_both_versions(self):
        for job, cells in plan.REDUCED.items():
            self.assertTrue(cells)
            self.assertTrue(all(cell in plan.FULL[job] for cell in cells), job)
        covered = {(c["shard"], c["database"]) for c in plan.REDUCED["integrated"]}
        covered |= {(c["shard"], "sqlite") for c in plan.REDUCED["core-only"]}
        self.assertEqual(covered, {(s, d) for s in SHARDS for d in ("pgsql", "mariadb", "sqlite")})
        self.assertEqual({c["nextcloud"] for c in plan.REDUCED["integrated"]}, {35, 36})
        self.assertEqual({c["database"] for c in plan.REDUCED["upgrade-import"]}, {"pgsql", "mariadb", "sqlite"})
        self.assertEqual({c["shard"] for c in plan.REDUCED["browser"]}, {"1/3", "2/3", "3/3"})

    def test_only_pull_requests_may_run_less(self):
        for event in ("push", "schedule", "workflow_dispatch", "anything"):
            self.assertEqual(self.choose(change("docs/API.md"), event=event), "full")

    def test_documentation(self):
        self.assertEqual(self.choose(change("docs/a.png", None), change("README.md")), "docs")
        self.assertEqual(self.choose(change("docs/API.md"), change("src/main.js")), "reduced")
        # Code renamed into the documentation is still a code change.
        self.assertEqual(self.choose(change("docs/a.md", previous_filename="lib/Service/A.php")), "reduced")

    def test_migrations_and_ci(self):
        for name in ("lib/Migration/Version1.php", "tests/ci/smoke.sh", ".github/workflows/reuse.yml"):
            self.assertEqual(self.choose(change("docs/API.md"), change(name)), "full", name)
        self.assertEqual(self.choose(change("lib/A.php", previous_filename="lib/Migration/Version1.php")), "full")
        self.assertEqual(self.choose(change("tests/ci/routes-expected.json")), "reduced")

    def test_database_specific_code(self):
        for line in ("$db->executeQuery('SELECT 1')", "$db->executeStatement($sql, [1])", "$db->executeQuery(",
                     "$db->getDatabaseProvider()", "$q->createFunction('COALESCE(a, 0)')", "$sql .= ' FOR UPDATE';"):
            for sign in "+-":
                self.assertEqual(self.choose(change("lib/Service/A.php", "@@ -1 +1 @@\n" + sign + line)), "full", line)
        # The portable query builder, and code that is only context around the change.
        self.assertEqual(self.choose(change("lib/Service/A.php", "@@ -1 +1 @@\n+$q->executeQuery()->fetchOne();")), "reduced")
        self.assertEqual(self.choose(change("lib/Service/A.php", "@@ -1,2 +1,2 @@\n $db->getDatabaseProvider()\n+$a = 1;")), "reduced")
        self.assertEqual(self.choose(change("tests/integration/a.php", "@@ -1 +1 @@\n+$db->executeQuery('SELECT 1')")), "reduced")

    def test_what_cannot_be_inspected_runs_the_full_set(self):
        self.assertEqual(self.choose(), "full")
        self.assertEqual(self.choose(change("lib/Service/A.php", None)), "full")
        self.assertEqual(self.choose(*[change("src/a.js")] * plan.API_FILE_LIMIT), "full")
        self.assertEqual(self.choose(change("lib/B.php", None, changes=0, previous_filename="lib/A.php")), "reduced")

    def test_output_lists_every_combination_that_does_not_run(self):
        with tempfile.TemporaryDirectory() as folder:
            out, summary, files = (Path(folder, name) for name in ("out", "summary", "files"))
            files.write_text(json.dumps(change("src/main.js")) + "\n")
            env = dict(os.environ, GITHUB_OUTPUT=str(out), GITHUB_STEP_SUMMARY=str(summary))
            run = subprocess.run([sys.executable, str(SCRIPT), "pull_request", str(files)], env=env,
                                 text=True, capture_output=True, check=True)
            outputs = dict(line.split("=", 1) for line in out.read_text().splitlines())
            self.assertEqual(outputs.pop("set"), "reduced")
            self.assertEqual({job: json.loads(cells) for job, cells in outputs.items()}, plan.REDUCED)
            listed = [line for line in summary.read_text().splitlines() if line.startswith("- ")]
            total = sum(map(len, plan.FULL.values()))
            self.assertEqual(len(listed), total - sum(map(len, plan.REDUCED.values())))
            self.assertIn("- integrated / Nextcloud 36 / finance / mysql", listed)
            self.assertIn(f"{len(listed)} of {total} combinations were NOT run", run.stdout)


if __name__ == "__main__":
    unittest.main()
