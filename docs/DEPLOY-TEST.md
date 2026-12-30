<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Deploy to the test instance

The workflow `deploy-test-instance.yml` keeps one test instance on the last commit of `main` that passed
the integration checks. It is off until a maintainer does the setup below.

## What happens

1. The integration workflow passes on a push to `main`, or a maintainer starts the deploy by hand.
2. A job without secrets builds the package with `make appstore`. It adds the run number to the version, for
   example `0.18.78.41`, because Nextcloud runs migrations only when the version grows. The repository does
   not change, and the next release is still newer.
3. A job in the protected environment sends the package through SSH. It runs no code of the repository.
4. The server checks the request, makes a backup of the database, changes the application, runs
   `occ upgrade` and checks the installed version.
5. If a step fails, the server puts back the previous application and database together.

One deploy runs at a time: the workflow has a queue and the server has a lock. The commit is in the summary
of the run and in `deploys.log` on the server.

## Setup

### 1. The server

Use an instance that only has synthetic data, never a copy of a real one. Mark it, or every deploy is refused:

```
occ config:system:set librefinance_synthetic_data --value true
```

Copy [`examples/deploy-test-receive.sh`](examples/deploy-test-receive.sh) to `/usr/local/bin`, owned by root.
The workflow never updates it. Then write `/etc/librefinance-deploy.conf`, also owned by root:

```bash
APP_DIR=/path/to/nextcloud/custom_apps/librefinance
STATE_DIR=/path/in/the/same/file/system   # backups, lock and logs; not served by the web server
occ() { php /path/to/nextcloud/occ "$@"; }
dump_database() { … ; }      # writes a complete backup to standard output
restore_database() { … ; }   # reads it from standard input
```

- `restore_database` must also remove tables created after the backup, for example by creating the
  database again before loading it.
- The account needs to write in the folder of `APP_DIR` and in `STATE_DIR`, and to run `occ` as Nextcloud
  requires. Give it nothing else.
- Files uploaded to Nextcloud are not in the backup.
- Install the application once by hand before the first deploy.

Try a failure on purpose before trusting it, for example with a `dump_database` that works and an `occ`
that returns an error for `upgrade`.

### 2. The key

Create a key only for this deploy. In `authorized_keys` of the account, allow only the receiver:

```
restrict,command="/usr/local/bin/deploy-test-receive.sh" ssh-ed25519 …
```

`restrict` turns off the terminal and every kind of forwarding. Whatever the client asks for, the server
runs the receiver, which accepts only `deploy <commit> <version> <sha256>`.

### 3. The environment

Do this **before** turning the workflow on. In the repository settings, create the environment
`test-instance`:

- Deployment branches: only `main`. This is what keeps other branches away from the secrets.
- Required reviewers, if each deploy should wait for a person.
- Environment secrets, not repository secrets: `DEPLOY_HOST`, `DEPLOY_USER`, `DEPLOY_KEY`,
  `DEPLOY_KNOWN_HOSTS` (the line of the server, checked in person) and, if it is not 22, `DEPLOY_PORT`.

### 4. Turn it on

Set the repository variable `DEPLOY_TEST_INSTANCE` to `enabled`. Any other value turns it off.

## Who can deploy

- A pull request never starts it: only a finished run of a **push** to `main` of this repository counts.
- A fork has neither the variable nor the environment.
- A manual run works only from `main`, and only for a commit whose checks passed there.
- The log of the workflow is public, so the server answers with one line and `ssh` messages are hidden.
  Details are in `deploy.log` in `STATE_DIR`.

## When a rollback fails

The instance stays in maintenance mode and later deploys are refused, so the backup is not overwritten. On
the server, read `deploy.log`, put back `previous` and `database.backup` from `STATE_DIR`, turn maintenance
mode off and remove the file `unfinished`. The same applies if the server stops during a deploy.
