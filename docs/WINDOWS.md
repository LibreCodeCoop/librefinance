<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
# LibreFinance on a Windows machine

For **development and tests only**, never for production. Nextcloud does not run on Windows itself:
it runs on Linux, inside WSL2 (the Linux that Windows installs).

| You want to | You need |
|---|---|
| Change the screens, run the frontend tests and build | Node.js, in PowerShell |
| Open LibreFinance in the browser | WSL2 with Docker, described below |

What was verified: the first row runs in CI on Windows Server (`windows-build.yml`). **The second row
was not tested on a Windows machine yet.** Please report what you find in
[issue #523](https://github.com/LibreCodeCoop/librefinance/issues/523).

## Frontend in PowerShell

Install [Git](https://git-scm.com/download/win) and [Node.js](https://nodejs.org/) 22.12 or newer.

```powershell
git clone https://github.com/LibreCodeCoop/librefinance.git
cd librefinance
npm ci --include=dev
npm test
npm run build
```

The scripts in `tests/ci/` and the PHP tests need Linux. Run them in WSL2.

## Complete environment in WSL2

Requirements: Windows 10 22H2 or Windows 11, 64 bits; virtualization turned on in the firmware; 8 GB
of memory (16 recommended); 15 GB of free disk space.

1. In PowerShell **as administrator**, install WSL2 with Ubuntu. Restart when asked, then choose a
   user name and a password.

   ```powershell
   wsl --install -d Ubuntu-24.04
   ```

2. Open **Ubuntu** in the Start menu. From here on, every command runs there. Install Docker Engine
   with the [official steps for Ubuntu](https://docs.docker.com/engine/install/ubuntu/), which verify
   the packages by signature, and let your user run it. Close Ubuntu and open it again after this.

   ```sh
   sudo usermod -aG docker "$USER"
   ```

3. Install Node.js 22.12 or newer, for example from [NodeSource](https://github.com/nodesource/distributions).
4. Get the development environment and LibreFinance. Keep them in the Linux folder (`~`). Under
   `/mnt/c` everything is much slower and file permissions fail.

   ```sh
   git clone https://github.com/LibreCodeCoop/nextcloud-docker-development.git
   mkdir -p workspace
   git clone https://github.com/LibreCodeCoop/librefinance.git workspace/librefinance
   (cd workspace/librefinance && npm ci --include=dev && npm run build)
   ```

5. Start it. The first time takes long, because the Nextcloud source is downloaded.

   ```sh
   cd nextcloud-docker-development
   NCDD_WORKSPACE="$HOME/workspace" DB_TYPE=sqlite VERSION_NEXTCLOUD=stable35 sh ./dev-worker librefinance up
   sh ./dev-worker librefinance logs
   sh ./dev-worker librefinance exec occ app:enable librefinance
   ```

   The log shows the address and the login when it is ready. Open the address in the Windows browser.
   The certificate belongs to this environment, so the browser warns about it.

| To | Command, in the `nextcloud-docker-development` folder |
|---|---|
| Start again after Windows restarts | `sh ./dev-worker librefinance up` |
| See whether it is running | `sh ./dev-worker librefinance status` |
| Delete the environment and its data | `sh ./dev-worker librefinance destroy` |
| Remove Ubuntu and **everything inside it** | in PowerShell: `wsl --unregister Ubuntu-24.04` |

Complete options: [workers of the development environment](https://github.com/LibreCodeCoop/nextcloud-docker-development/blob/main/docs/worker-workspaces.md).

## Installer made by the community

[mohrzen/librefinance-windows](https://github.com/mohrzen/librefinance-windows) does these steps with a
PowerShell script. It is not maintained by this project. Before it can be recommended here, it needs a
license, and it must verify the files that it downloads.

## Common problems

| Message | What to do |
|---|---|
| `bad interpreter: /bin/sh^M` | the clone was made in Windows with converted line endings. Clone again inside Ubuntu |
| `Virtual Machine Platform` or error `0x80370102` | turn on virtualization in the firmware of the computer |
| `Cannot connect to the Docker daemon` | run `sudo service docker start` |
| The page answers `502` | Nextcloud is still starting. Wait and look at the log |
