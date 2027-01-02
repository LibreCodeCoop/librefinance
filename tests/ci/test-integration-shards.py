#!/usr/bin/env python3
# SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
# SPDX-License-Identifier: AGPL-3.0-or-later

from pathlib import Path
import re
import subprocess
import unittest

ROOT = Path(__file__).resolve().parents[2]
SHARDS = ["core", "finance", "reports-import", "governance"]
# Governance suites depend on the order of the instance policies: they stay in smoke.sh.
DECLARING_SHARDS = SHARDS[:3]


def bash(code, *args):
    return subprocess.run(["bash", "-euc", code, "test-shards", *args],
                          cwd=ROOT, text=True, capture_output=True, check=False)


def declared_suites(directory):
    """Suites whose own file names their shard, as lf_declared_suites() finds them."""
    found = {}
    for path in (ROOT / directory).glob("*.php"):
        for line in re.findall(r"^.*LF-CI-Shard.*$", path.read_text(), re.M):
            found.setdefault(path.stem, []).append(line)
    return found


class IntegrationShardTest(unittest.TestCase):
    def test_declared_suites_run_once_in_a_known_shard(self):
        smoke = (ROOT / "tests/ci/smoke.sh").read_text()
        self.assertEqual(re.findall(r"^  lf_run_declared_suites (\S+)$", smoke, re.M), DECLARING_SHARDS)
        for shard in DECLARING_SHARDS:
            block = re.search(rf"^lf_integration_{shard.replace('-', '_')}\(\) \{{\n(.*?)^\}}", smoke, re.M | re.S)[1]
            self.assertIn(f"  lf_run_declared_suites {shard}\n", block)
        expected = {shard: [] for shard in DECLARING_SHARDS}
        for directory in ("tests/integration", "tests/integration/domains"):
            for name, lines in declared_suites(directory).items():
                with self.subTest(suite=name):
                    self.assertEqual(len(lines), 1, "one shard per suite")
                    self.assertIn(lines[0], [f"// LF-CI-Shard: {shard}" for shard in DECLARING_SHARDS])
                expected[lines[0].rpartition(" ")[2]].append(f"{directory}/{name}.php")
        body = re.search(r"^lf_run_declared_suites\(\) \{\n.*?^\}", smoke, re.M | re.S)[0]
        for shard, files in expected.items():
            result = bash("set -o pipefail\nsource tests/ci/integration-shards.sh\n" + body
                          + "\nassert_integration_complete() { echo \"$1\"; }\nlf_run_declared_suites \"$1\"", shard)
            self.assertEqual(result.returncode, 0, result.stderr)
            self.assertEqual(result.stdout.splitlines(),
                             [f"/var/www/html/custom_apps/librefinance/{file}" for file in sorted(files)])

    def test_full_dispatch_and_each_matrix_cell(self):
        code = '''
source tests/ci/integration-shards.sh
lf_integration_core() { echo SUITE core; }
lf_integration_finance() { echo SUITE finance; }
lf_integration_reports_import() { echo SUITE reports-import; }
lf_integration_governance() { echo SUITE governance; }
lf_run_integration_shards "$1"
'''
        for requested in ["all", *SHARDS]:
            with self.subTest(shard=requested):
                result = bash(code, requested)
                self.assertEqual(result.returncode, 0, result.stderr)
                expected = SHARDS if requested == "all" else [requested]
                markers = [line for line in result.stdout.splitlines()
                           if line.startswith(("LF_INTEGRATION_", "SUITE "))]
                self.assertEqual(markers, [line for shard in expected for line in (
                    f"LF_INTEGRATION_SHARD_START {shard}",
                    f"SUITE {shard}", f"LF_INTEGRATION_SHARD_PASS {shard}")])

    def test_governance_behat_loop_preserves_dispatcher_identity(self):
        smoke = (ROOT / "tests/ci/smoke.sh").read_text()
        block = re.search(r'^  if \[ "\$\{LF_RUN_BEHAT:-1\}" = 1 \]; then\n(.*?)^  fi$', smoke, re.M | re.S)[0]
        code = "source tests/ci/integration-shards.sh\ncompose() { printf '%s\\n' \"BEHAT $*\"; }\ntest() { return 0; }\nexport LF_TEST_USER_PASS=synthetic\nlf_integration_governance() {\n" + block + "\n}\nlf_run_integration_shards governance"
        # Stub only the Behat executable and command. The real shell block runs
        # under the real dispatcher, including Bash's dynamic local scope.
        for enabled in ("0", "1"):
            result = bash("export LF_RUN_BEHAT=" + enabled + "\n" + code)
            self.assertEqual(result.returncode, 0, result.stderr)
            self.assertIn("LF_INTEGRATION_SHARD_PASS governance", result.stdout)
            self.assertNotIn("LF_INTEGRATION_SHARD_PASS 2/2", result.stdout)
            if enabled == "1":
                self.assertIn("run-shards.sh 1/2", result.stdout)
                self.assertIn("run-shards.sh 2/2", result.stdout)

    def test_config_mount_guard_rejects_previous_container(self):
        code = r"""
source tests/ci/integration-shards.sh
docker() {
  case "$1" in
    ps) [ "$SCENARIO" != list-error ] || return 1; printf '%s\n' fake ;;
    inspect) [ "$SCENARIO" != inspect-error ] || return 1
      case "$SCENARIO" in
        same) printf '%s\n' "$TARGET" ;;
        other) printf '%s\n' "$TARGET-other" ;;
      esac ;;
    *) return 99 ;;
  esac
}
export TARGET="$PWD/tests/ci/.runtime-config"
lf_require_unused_config "$TARGET"
"""
        for scenario, success in (("same", False), ("other", True), ("list-error", False), ("inspect-error", False)):
            with self.subTest(scenario=scenario):
                result = bash("export SCENARIO=" + scenario + "\n" + code)
                self.assertEqual(result.returncode == 0, success, result.stderr)
                if not success:
                    self.assertNotEqual(result.returncode, 127, "guard function missing")

    def test_unknown_shard_fails_before_installation(self):
        result = bash('source tests/ci/integration-shards.sh; lf_run_integration_shards "$1"', "typo")
        self.assertEqual(result.returncode, 2)
        self.assertEqual(result.stdout, "")
        self.assertIn("Unknown integration shard", result.stderr)
        result = bash('LF_INTEGRATION_SHARD=typo bash tests/ci/smoke.sh')
        self.assertEqual(result.returncode, 2)
        self.assertIn("Unknown integration shard", result.stderr)
        for mode in ("LF_RUN_PLAYWRIGHT=1", "LF_BROWSER_DEBUG_ONLY=1"):
            result = bash(mode + " LF_INTEGRATION_SHARD=finance bash tests/ci/smoke.sh")
            self.assertEqual(result.returncode, 2)
            self.assertIn("cannot run browser tests", result.stderr)

    def test_failed_suite_does_not_emit_pass_or_continue(self):
        result = bash('''
source tests/ci/integration-shards.sh
lf_integration_core() { false; echo UNREACHABLE; }
lf_integration_finance() { echo UNREACHABLE; }
lf_run_integration_shards all
''')
        self.assertNotEqual(result.returncode, 0)
        self.assertEqual(result.stdout.splitlines(), ["LF_INTEGRATION_SHARD_START core"])

    def test_matrix_contains_every_shard_once_and_passes_selector(self):
        workflow = (ROOT / ".github/workflows/finance-integration.yml").read_text()
        for job in ("integrated", "core-only"):
            with self.subTest(job=job):
                block = re.search(rf"^  {job}:\n(.*?)(?=^  [\w-]+:|\Z)", workflow, re.M | re.S)
                self.assertIsNotNone(block)
                matrix = re.findall(r"^        shard: \[(.*?)\]$", block[1], re.M)
                self.assertEqual(len(matrix), 1)
                self.assertEqual([x.strip() for x in matrix[0].split(",")], SHARDS)
                self.assertEqual(block[1].count("LF_INTEGRATION_SHARD: ${{ matrix.shard }}"), 1)
                self.assertIn("${{ matrix.shard }}", block[1].splitlines()[0])
                self.assertNotRegex(block[1], r"(?m)^        (?:exclude|include):", msg="Matrix exceptions require explicit coverage proof")
        self.assertIn("needs: [contracts, integrated, browser, core-only, upgrade-import]", workflow)

    def test_supported_matrix_and_upgrade_are_preserved(self):
        workflow = (ROOT / ".github/workflows/finance-integration.yml").read_text()
        blocks = {job: re.search(rf"^  {job}:\n(.*?)(?=^  [\w-]+:|\Z)", workflow, re.M | re.S)[1]
                  for job in ("integrated", "core-only", "upgrade-import", "browser")}
        for job, block in blocks.items():
            self.assertEqual(re.findall(r"^        nextcloud: \[(.*?)\]$", block, re.M), ["35, 36"], job)
        db = re.findall(r"^        database: \[(.*?)\]$", blocks["integrated"], re.M)
        self.assertIn(db, [["pgsql, sqlite, mariadb"], ["pgsql, sqlite, mariadb, mysql"]])
        self.assertEqual(re.findall(r"^        database: \[(.*?)\]$", blocks["upgrade-import"], re.M), db)
        self.assertIn("LF_TEST_DATABASE: ${{ matrix.database }}", blocks["integrated"])
        self.assertIn("LF_TEST_DATABASE: sqlite", blocks["core-only"])
        self.assertIn("shard: ['1/3', '2/3', '3/3']", blocks["browser"])

    def test_root_integration_inventory_includes_every_runnable_suite(self):
        smoke = (ROOT / "tests/ci/smoke.sh").read_text()
        direct = {name for loop in re.findall(r"for script in (.*?); do", smoke)
                  for name in loop.split()}
        direct.update(re.findall(r'/(?:librefinance)/tests/integration/([\w-]+)\.php', smoke))
        discovered = {p.stem for p in (ROOT / "tests/integration").glob("*.php")}
        # These fragments run within basic.php (or are its test harness).
        fragments = {"TestHarness", "journal-reversal", "activity-feed", "business-dates"}
        declared = set(declared_suites("tests/integration"))
        self.assertFalse(declared & (direct | fragments), "listed and declared")
        self.assertEqual(direct | fragments | declared, discovered)
        self.assertIn("require __DIR__ . '/journal-reversal.php';", (ROOT / "tests/integration/basic.php").read_text())
        self.assertIn("require __DIR__ . '/activity-feed.php';", (ROOT / "tests/integration/journal-reversal.php").read_text())
        self.assertIn("require __DIR__ . '/business-dates.php';", (ROOT / "tests/integration/journal-reversal.php").read_text())

    def test_named_suite_evidence_requires_one_positive_count(self):
        smoke = (ROOT / "tests/ci/smoke.sh").read_text()
        body = re.search(r"^assert_integration_complete\(\) \{\n.*?^\}", smoke, re.M | re.S)[0]
        path = "/var/www/html/custom_apps/librefinance/tests/integration/basic.php"
        code = body + "\n" + """
compose() { printf '%s\\n' "$TEST_OUTPUT"; return "$TEST_EXIT"; }
export LF_TEST_USER_PASS=synthetic
assert_integration_complete "$1"
"""
        for output, exit_code, passed in [("ALL CHECKS PASSED: 17", 0, True),
                ("PASS: incomplete", 0, False), ("ALL CHECKS PASSED: 0", 0, False),
                ("ALL CHECKS PASSED: 17\nALL CHECKS PASSED: 17", 0, False),
                ("FAILED: example\nALL CHECKS PASSED: 17", 0, False),
                ("ALL CHECKS PASSED: 17", 1, False)]:
            with self.subTest(output=output, exit_code=exit_code):
                import os
                env = dict(os.environ, TEST_OUTPUT=output, TEST_EXIT=str(exit_code))
                result = subprocess.run(["bash", "-euc", code, "test", path],
                                        cwd=ROOT, text=True, capture_output=True, env=env, check=False)
                self.assertEqual(result.returncode == 0, passed, result.stderr)
                self.assertEqual("LF_INTEGRATION_SUITE_PASS " in result.stdout, passed)

    def test_nested_banking_suite_is_not_a_second_matrix_entry(self):
        smoke = (ROOT / "tests/ci/smoke.sh").read_text()
        banking = (ROOT / "tests/integration/domains/banking.php").read_text()
        fragment = "require __DIR__ . '/banking-provider-staging.php';"
        self.assertEqual(banking.count(fragment), 1)
        self.assertLess(banking.index(fragment), banking.index("$t->finish();"))
        # Every domain runner must belong to exactly one named shard. A test
        # appended outside the dispatcher must not silently count as assigned.
        blocks = [re.search(rf"^lf_integration_{name.replace('-', '_')}\(\) \{{\n(.*?)^\}}", smoke, re.M | re.S)[1]
                  for name in SHARDS]
        pattern = r'assert_integration_complete "[^"\n]*/domains/([\w-]+)\.php"'
        grouped = "\n".join(blocks)
        loops = re.findall(r"for domain_test in (.*?); do", grouped)
        self.assertEqual(loops, re.findall(r"for domain_test in (.*?); do", smoke))
        self.assertEqual(re.findall(pattern, grouped), re.findall(pattern, smoke))
        scheduled = [name for loop in loops for name in loop.split()] + re.findall(pattern, grouped)
        self.assertEqual(scheduled.count("banking"), 1)
        # Nested suites run inside banking.php, never as matrix entries of their own.
        nested = {"banking-provider-staging", "banking-pix-refunds", "banking-charges", "banking-payee-verify",
                  "banking-payment-batches"}
        self.assertFalse(nested & set(scheduled))
        self.assertEqual(len(scheduled), len(set(scheduled)))
        discovered = {p.stem for p in (ROOT / "tests/integration/domains").glob("*.php")}
        declared = set(declared_suites("tests/integration/domains"))
        self.assertFalse(declared & (set(scheduled) | nested), "listed and declared")
        self.assertEqual(set(scheduled) | nested | declared, discovered)


if __name__ == "__main__":
    unittest.main()
