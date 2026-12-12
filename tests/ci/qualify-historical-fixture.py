#!/usr/bin/env python3
# SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Allow the pinned, unsupported historical preview to seed a synthetic NC35 lab.

Only the historical fixture descriptor is changed. This is not a claim that
an old NC36-only release was deployable on NC35.
"""
from pathlib import Path
import subprocess
import sys

pins = {
    ".ci-legacy-core": "caf8fddd9335af9732ac6b1971b9a1c4c998477a",
    ".ci-pre-saas-core": "192bfb0b479adb62356381acc2e61e58f94d67f7",
}
if len(sys.argv) != 2 or sys.argv[1] not in pins:
    raise SystemExit("Expected a pinned historical fixture directory")
directory = Path(sys.argv[1])
if directory.is_symlink() or directory.resolve().parent != Path.cwd().resolve():
    raise SystemExit("Unexpected fixture location")
if subprocess.check_output(["git", "-C", str(directory), "rev-parse", "HEAD"], text=True).strip() != pins[sys.argv[1]]:
    raise SystemExit("Unexpected historical fixture revision")
manifest = directory / "appinfo/info.xml"
if manifest.is_symlink():
    raise SystemExit("Unexpected fixture manifest symlink")
source = manifest.read_text()
old = '<nextcloud min-version="36" max-version="36"/>'
if source.count(old) != 1:
    raise SystemExit("Unexpected historical Nextcloud declaration")
manifest.write_text(source.replace(old, '<nextcloud min-version="35" max-version="36"/>'))
print("Qualified test-only historical descriptor for Nextcloud 35")
