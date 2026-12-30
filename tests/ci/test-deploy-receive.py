#!/usr/bin/env python3
# SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Run docs/examples/deploy-test-receive.sh against a pretended instance: no server, no Nextcloud."""
import hashlib
import io
import os
import subprocess
import tarfile
import tempfile
import unittest
from pathlib import Path

SCRIPT = Path(__file__).resolve().parents[2] / 'docs/examples/deploy-test-receive.sh'
COMMIT = 'a' * 40
# "occ" keeps its state in files; the database is one file that the upgrade changes.
CONFIG = '''
APP_DIR="$ROOT/apps/librefinance"
STATE_DIR="$ROOT/state"
occ() {
  echo "$*" >> "$ROOT/occ.log"
  case "$*" in
    'config:system:get librefinance_synthetic_data') cat "$ROOT/synthetic" ;;
    'maintenance:mode --on') echo true > "$ROOT/maintenance" ;;
    'maintenance:mode --off') echo false > "$ROOT/maintenance" ;;
    'upgrade --no-interaction')
      echo migrated > "$ROOT/database"
      [ ! -e "$ROOT/break-upgrade" ] || return 1
      sed -n 's:.*<version>\\(.*\\)</version>.*:\\1:p' "$APP_DIR/appinfo/info.xml" > "$ROOT/installed" ;;
    'config:app:get librefinance installed_version') cat "$ROOT/installed" ;;
    'status --output=json') echo "{\\"maintenance\\":$(cat "$ROOT/maintenance"),\\"needsDbUpgrade\\":false}" ;;
  esac
}
dump_database() { [ ! -e "$ROOT/break-dump" ] && cat "$ROOT/database"; }
restore_database() { [ ! -e "$ROOT/break-restore" ] && cat > "$ROOT/database"; }
'''


def package(version='1.2.3.4', extra=None, link=False):
    data = io.BytesIO()
    with tarfile.open(fileobj=data, mode='w:gz') as tar:
        for name, text in {'librefinance/appinfo/info.xml': f'<version>{version}</version>', **(extra or {})}.items():
            info = tarfile.TarInfo(name)
            info.size = len(text)
            tar.addfile(info, io.BytesIO(text.encode()))
        if link:
            info = tarfile.TarInfo('librefinance/link')
            info.type, info.linkname = tarfile.SYMTYPE, '/etc'
            tar.addfile(info)
    return data.getvalue()


class DeployReceive(unittest.TestCase):
    def setUp(self):
        folder = tempfile.TemporaryDirectory()
        self.addCleanup(folder.cleanup)
        self.root = Path(folder.name)
        (self.root / 'apps/librefinance/appinfo').mkdir(parents=True)
        (self.root / 'apps/librefinance/appinfo/info.xml').write_text('<version>1.2.3.1</version>')
        for name, text in {'database': 'original', 'installed': '1.2.3.1', 'maintenance': 'false', 'synthetic': 'true', 'config': CONFIG}.items():
            (self.root / name).write_text(text)

    def deploy(self, data=None, request=None):
        data = package() if data is None else data
        request = request or f'deploy {COMMIT} 1.2.3.4 {hashlib.sha256(data).hexdigest()}'
        run = subprocess.run(['bash', str(SCRIPT)], input=data, capture_output=True, timeout=30, env={
            'PATH': os.environ['PATH'], 'ROOT': str(self.root), 'SSH_ORIGINAL_COMMAND': request,
            'LIBREFINANCE_DEPLOY_CONFIG': str(self.root / 'config')})
        self.assertEqual(b'', run.stderr)
        self.assertEqual(1, run.stdout.count(b'\n'), 'one line for the public log')
        return run.returncode, run.stdout.decode()

    def read(self, name):
        return (self.root / name).read_text().strip()

    def assert_previous(self):
        self.assertIn('1.2.3.1', self.read('apps/librefinance/appinfo/info.xml'))
        self.assertEqual(('original', 'false'), (self.read('database'), self.read('maintenance')))

    def test_a_deploy_is_installed_and_recorded(self):
        code, said = self.deploy()
        self.assertEqual((0, f'deploy: {COMMIT} is running as 1.2.3.4\n'), (code, said))
        self.assertEqual(('migrated', '1.2.3.4', 'false'), (self.read('database'), self.read('installed'), self.read('maintenance')))
        self.assertRegex(self.read('state/deploys.log'), f'deployed {COMMIT} 1.2.3.4$')
        self.assertEqual(0o755, (self.root / 'apps/librefinance').stat().st_mode & 0o777)
        self.assertEqual([], list((self.root / 'state').glob('work.*')))
        newer = package('1.2.3.5')
        self.assertEqual(0, self.deploy(newer, f'deploy {COMMIT} 1.2.3.5 {hashlib.sha256(newer).hexdigest()}')[0])

    def test_a_failed_upgrade_restores_version_and_database(self):
        (self.root / 'break-upgrade').touch()
        code, said = self.deploy()
        self.assertEqual(1, code)
        self.assertIn('were restored', said)
        self.assert_previous()
        self.assertIn('rolled-back', self.read('state/deploys.log'))
        (self.root / 'break-upgrade').unlink()
        self.assertEqual(0, self.deploy()[0])

    def test_a_failed_restore_stays_in_maintenance_and_stops_later_deploys(self):
        (self.root / 'break-upgrade').touch()
        (self.root / 'break-restore').touch()
        self.assertIn('could NOT be restored', self.deploy()[1])
        self.assertEqual('true', self.read('maintenance'))
        self.assertEqual('original', self.read('state/database.backup'))
        self.assertIn('needs a person', self.deploy()[1])

    def test_without_a_backup_nothing_changes(self):
        (self.root / 'break-dump').touch()
        self.assertIn('nothing was changed', self.deploy()[1])
        self.assert_previous()

    def test_only_the_deploy_command_is_accepted(self):
        for request in ['bash', 'deploy', f'deploy {COMMIT} 1.2.3.4 {"0" * 64}; id', f'deploy {COMMIT[1:]}g 1.2.3.4 {"0" * 64}', f'deploy {COMMIT} 1.2.3 {"0" * 64}']:
            self.assertEqual((1, 'deploy: request refused\n'), self.deploy(request=request))
        self.assertFalse((self.root / 'occ.log').exists())

    def test_a_wrong_package_never_reaches_the_instance(self):
        for data, reason in [(package('9.9.9.9'), 'another version'), (package(extra={'../evil': 'x'}), 'unexpected path'),
                (package(extra={'librefinance/../../evil': 'x'}), 'unexpected path'), (package(link=True), 'unexpected link'), (b'no', 'cannot be read')]:
            self.assertIn(reason, self.deploy(data)[1])
        self.assertIn('checksum', self.deploy(request=f'deploy {COMMIT} 1.2.3.4 {"0" * 64}')[1])
        self.assertNotIn('maintenance:mode', self.read('occ.log'))
        self.assert_previous()

    def test_only_an_instance_marked_as_synthetic(self):
        (self.root / 'synthetic').write_text('')
        self.assertIn('not marked as synthetic', self.deploy()[1])
        self.assert_previous()


if __name__ == '__main__':
    unittest.main()
