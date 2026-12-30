<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Backup and restore guide

For people who host Nextcloud and LibreFinance themselves, on one server. It uses free tools only.

LibreFinance does not make backups and cannot check them. It has no separate database or folder: a complete backup of Nextcloud is a complete backup of LibreFinance. A backup of LibreFinance alone is not possible, and neither is restoring a single workspace.

A backup does not replace the records and documents that the law requires you to keep, or their retention periods.

## What must be in the backup

| Part | Why |
| --- | --- |
| Database | Ledger, documents, contacts, permissions and every other record |
| `data/` directory | Attachments, receipts and logos. With SQLite, also the database. With server-side encryption, also its keys (`files_encryption`) |
| `config/` directory | `config.php` holds `secret`, `instanceid` and `passwordsalt` |
| `custom_apps/` and `themes/` | The exact app versions that match the database |

**Never lose `config.php`.** Nextcloud encrypts stored credentials, such as those of a bank connection, with its `secret`. Without it the ledger can still be read, but every stored credential must be entered again. With server-side encryption, the attachments cannot be read either.

If you use object storage (S3 or similar) as primary storage, the files are **not** in `data/`. Back up the bucket as well, with versioning or a copy in another account.

## Which tool

Checked on 29 December 2026.

| Tool | Free | Encrypted copy elsewhere | Notes |
| --- | --- | --- | --- |
| [restic](https://restic.net) 0.20.0 | Yes, BSD-2-Clause | Yes, always encrypted; SFTP, S3 and others | **Recommended.** One program. It copies files, so you dump the database first, as below |
| [BorgBackup](https://www.borgbackup.org) 1.4.5 | Yes, BSD | Yes, over SSH | Equivalent to restic if you already use it. Dump the database first |
| [Nextcloud All-in-One](https://github.com/nextcloud/all-in-one) | Yes, AGPL-3.0 | Yes, it uses BorgBackup | Use its built-in backup if you installed Nextcloud with All-in-One |
| [NG Backup](https://github.com/dillardblom/ng_backup) 1.3.1 | Yes, AGPL | Yes | Community app, in the App Store for Nextcloud 32 to 35. No shell needed for the backup. Its README says external mounts and object storage as primary storage are not covered: read its limitations first. Not tested with this guide |
| [Backup](https://github.com/nextcloud/backup) app | Yes, AGPL-3.0 | Yes | **Do not use here.** Its newest App Store release (1.4.0, January 2024) supports only Nextcloud 28 |

Versions and dates come from each project's releases and from the Nextcloud App Store.

## Prepare the copy outside the server

A backup on the same computer is lost together with it. Use another machine or a storage service. restic encrypts everything before it leaves the server.

```sh
# As root. Any restic address works: sftp:user@host:/path, s3:https://..., /mnt/disk
install -m 700 -d /etc/librefinance-backup
openssl rand -base64 32 > /etc/librefinance-backup/password
chmod 600 /etc/librefinance-backup/password
export RESTIC_REPOSITORY='sftp:backup@backup.example.org:/srv/nextcloud'
export RESTIC_PASSWORD_FILE=/etc/librefinance-backup/password
restic init
```

### Keep the keys safe

Without the restic password the backup cannot be opened, by anyone. Keep two copies outside the server and outside the backup itself:

1. in a password manager of the organization, readable by two people;
2. on paper, in a sealed envelope in another place.

Write next to it the address of the repository and the name of the tool. Do not send the password by e-mail or chat, and do not store it in Nextcloud: it would be locked inside the backup it opens. When someone who knew it leaves, add a new password (`restic key add`) and remove the old one.

## Back up

Save as `/usr/local/sbin/librefinance-backup`, with mode 700. Adjust the first lines and keep only the dump of your database. Nextcloud stays in maintenance mode during the copy, so files and database match.

```sh
#!/bin/sh
set -eu
NC=/var/www/nextcloud
DUMP=/var/backups/librefinance
export RESTIC_REPOSITORY='sftp:backup@backup.example.org:/srv/nextcloud'
export RESTIC_PASSWORD_FILE=/etc/librefinance-backup/password

occ() { sudo -u www-data php "$NC/occ" "$@"; }
finish() {
  result=$?
  occ maintenance:mode --off
  # occ commands of apps do not run in maintenance mode, so the report comes last.
  if [ "$result" -eq 0 ]; then
    occ librefinance:backup:report backup success --tool='restic'
  else
    occ librefinance:backup:report backup failed --tool='restic'
  fi
  exit "$result"
}
trap finish EXIT

install -m 700 -d "$DUMP"
occ maintenance:mode --on

# MariaDB (use mysqldump for MySQL). The password is read from /root/.my.cnf, mode 600.
mariadb-dump --single-transaction --default-character-set=utf8mb4 nextcloud > "$DUMP/database.sql"
# PostgreSQL
# sudo -u postgres pg_dump nextcloud > "$DUMP/database.sql"
# SQLite: no dump. The database is a file in data/, closed by the maintenance mode.

restic backup "$DUMP" "$NC/config" "$NC/data" "$NC/custom_apps" "$NC/themes"
restic check
restic forget --keep-daily 14 --keep-weekly 8 --keep-monthly 24 --prune
```

If `data/` is outside the Nextcloud directory (`datadirectory` in `config.php`), use its real path. Run the script once by hand, then every night:

```
30 2 * * * root /usr/local/sbin/librefinance-backup
```

In containers, run `occ` and the dump with `docker exec`, and give restic the volume paths.

## Restore on another machine

Do this once now, and again at least every six months. A backup that was never restored is only a hope. Use a machine **without** access to the real one and without outgoing e-mail, so the copy does not notify people or contact a bank.

1. Install the same Nextcloud version, PHP and database engine as the original. Do not run the setup page. Install restic.
2. Restore the files and put them in place:

   ```sh
   restic restore latest --target /srv/restored
   rsync -Aax /srv/restored/var/www/nextcloud/ /var/www/nextcloud/
   chown -R www-data:www-data /var/www/nextcloud/config /var/www/nextcloud/data /var/www/nextcloud/custom_apps
   ```

3. Read `dbname`, `dbuser` and `dbpassword` in `config/config.php`. Create that user and an empty database, then import the dump. The examples use `nextcloud` for both names; the user is often another one, such as `oc_admin`:

   ```sh
   # MariaDB or MySQL
   mariadb -e "CREATE DATABASE nextcloud CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci"
   mariadb -e "CREATE USER 'nextcloud'@'localhost' IDENTIFIED BY '<dbpassword>'; GRANT ALL ON nextcloud.* TO 'nextcloud'@'localhost'"
   mariadb nextcloud < /srv/restored/var/backups/librefinance/database.sql
   # PostgreSQL: the import stops if the user (role) does not exist
   sudo -u postgres createuser --pwprompt nextcloud
   sudo -u postgres createdb --owner=nextcloud nextcloud
   sudo -u postgres psql -v ON_ERROR_STOP=1 -d nextcloud < /srv/restored/var/backups/librefinance/database.sql
   # SQLite: nothing to do, the database came with data/
   ```

4. In `config/config.php`, change only what is different on this machine: `dbhost`, `datadirectory`, `trusted_domains` and `overwrite.cli.url`. Never change `secret`, `instanceid` or `passwordsalt`.
5. Leave maintenance mode and check the installation:

   ```sh
   sudo -u www-data php /var/www/nextcloud/occ maintenance:mode --off
   sudo -u www-data php /var/www/nextcloud/occ status
   ```

6. Only when this machine **replaces** the original: run `occ maintenance:data-fingerprint`, so that the clients do not delete newer files.

### Check the result

Before the backup, write down the first two items on the original installation.

- **Balances:** each bank account has the same balance, and the trial balance has the same totals.
- **Attachments:** open the newest and the oldest attachment.
- **Stored credentials:** a bank connection or other integration still shows its settings without asking for the credential again. Do not send a payment from the test machine.
- **People:** sign in as an ordinary user and see only the expected workspaces.

Then tell the original installation that the test was done, and erase the test machine:

```sh
sudo -u www-data php /var/www/nextcloud/occ librefinance:backup:report restore-test success --tool='restic'
```

## What LibreFinance shows

Any backup tool can report with one command:

```
occ librefinance:backup:report <backup|restore-test> <success|partial|failed> --tool='<name>' [--at=<Unix timestamp>]
```

Report `partial` when something was left out, for example when files were unreadable. Only the kind, the result, the time and the name of the tool are stored. A name with a slash, `@` or colon is refused, so a path or credential cannot be recorded by mistake.

The administration settings of LibreFinance and the Nextcloud overview show administrators the last report of each kind. They warn when there is none, when it failed or was partial, when the backup is older than 7 days, and when the restore test is older than 180 days. This reads two stored values and contacts no other service. A successful report means only that the tool said so.

## What was tried with this guide

On 29 December 2026 an automated script followed the backup and restore steps in containers, with Nextcloud 35.0.4, restic 0.20.0 and synthetic data. The repository was a local directory, not a remote address.

| Database | Result |
| --- | --- |
| MariaDB 11 | Restored on a clean installation: same account balances, workspaces, members, attachment and stored credential. With another `secret`, the credential could not be read |
| SQLite | Attachment and stored credential restored. That installation had no ledger entries, so balances were not compared |
| PostgreSQL 17 | The first import stopped because the database user did not exist. Step 3 was corrected, but **not** tried again |
| MySQL | Not tried |

Nobody has yet followed this guide by hand on a real server.
