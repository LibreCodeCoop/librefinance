---
# SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
name: run-librefinance
description: Build, run, test and drive LibreFinance in a disposable Nextcloud. Use when asked to start LibreFinance, open or screenshot a screen, check a change in the real app, call its API, or run its unit, frontend or browser tests.
---

LibreFinance is a Nextcloud app, so it only runs inside a Nextcloud. `lab.sh` starts a disposable
one (SQLite, loopback only) with this checkout mounted read-only; `driver.mjs` drives it in headless
Chromium and reuses `tests/e2e/helpers.mjs`. Paths are relative to the repository root.

## Prerequisites

Docker, Node >= 22.12, Composer, curl, openssl and Chromium at `/usr/bin/chromium`. The
`nextcloud:35.0.4-apache` image takes about 2 GB. PHP on the host is only used by Composer.

## Build

```bash
npm ci --include=dev
npm run build
```

`js/` and `css/` are generated and ignored by Git. Never commit them.

## Run (agent path)

```bash
.claude/skills/run-librefinance/lab.sh up
```

It takes about a minute and ends with `READY http://127.0.0.1:18890`. Then pipe commands to the driver:

```bash
node .claude/skills/run-librefinance/driver.mjs <<'CMDS'
login
space organization
view Lançamentos contábeis
click button:has-text("Registrar entrada ou saída")
wait [role=dialog]
click [role=dialog] button:has-text("Receita")
click #lf-journal-counterpart
click [role=option]
fill [role=dialog] input[placeholder="0,00"] => 123,45
fill [role=dialog] input[placeholder^="Ex.:"] => Receita de teste
click [role=dialog] button[type=submit]
gone [role=dialog]
wait text=Receita de teste
ss posted
api /api/spaces/1/income-statement?from=2026-01-01&to=2026-12-31
errors
CMDS
```

On a new lab the last `api` line returns `"netResultMinor":12345` while the current year is 2026;
change the dates otherwise. Look at the screenshot too.

Screenshots go to `build/run-lab/shots/`. The driver exits 1 on the first failure and saves `failure.png`.
Each run is a new browser session, so start with `login`. Data stays in the lab between runs.

| Command | What it does |
|---|---|
| `login` | signs in as `lfmaintestA` and opens the app |
| `space [personal\|collective\|organization]` | creates a workspace and selects it |
| `view <name>` | opens a screen by its Portuguese menu name, such as `Relatórios` |
| `goto <path>` | opens a URL path and prints the HTTP status |
| `click <selector>`, `press <key>` | Playwright selector or key |
| `fill <selector> => <value>` | fills a field |
| `wait <selector>`, `gone <selector>` | waits until it is visible or hidden |
| `text [selector]` | prints the text |
| `api <path>` | GET under `/apps/librefinance` with the browser session |
| `eval <js>` | runs JavaScript in the page |
| `ss [name]` | takes a screenshot |
| `errors` | prints and clears console, page and HTTP errors |

Other lab commands:

```bash
.claude/skills/run-librefinance/lab.sh occ app:list --enabled
.claude/skills/run-librefinance/lab.sh logs 5
.claude/skills/run-librefinance/lab.sh down   # deletes the lab, its data and the screenshots
```

PHP changes apply on the next request. Run `npm run build` again after changing `src/`. After
changing the version or a migration, recreate the lab with `down` and `up`.

`LF_RUN_PORT`, `LF_RUN_NAME` and `LF_RUN_IMAGE` override the defaults of `lab.sh`.

## Run (human path)

Open `http://127.0.0.1:18890` as `lfmaintestA` or `admin`. The password is in `build/run-lab/lab.env`.

## Test

```bash
npm test
composer install --no-interaction --ignore-platform-req=php
docker exec -w /var/www/html/custom_apps/librefinance librefinance-run \
  php vendor/bin/phpunit --configuration phpunit.xml --testsuite unit --no-coverage --do-not-cache-result
```

One browser spec against the lab:

```bash
(set -a; . build/run-lab/lab.env; LF_E2E_CHROMIUM_PATH=/usr/bin/chromium \
  npx playwright test tests/e2e/search-focus.spec.mjs)
```

Specs that need more users, groups or the fixture apps only pass in the full CI lab (`tests/ci/smoke.sh`).
Integration tests and MariaDB/PostgreSQL are also covered there, not by this lab.

## Gotchas

- **The entry dialog repeats the amount before posting** ("Confira antes de contabilizar"), so
  `wait text=R$ 123,45` passes with nothing saved. Use `gone [role=dialog]`, then check the list or the API.
- **Posted entries cannot be deleted.** Repeating the example adds to the totals. Use `space` for a clean workspace.
- **`openFinanceAction()` in the e2e helpers is outdated for "Despesa já paga" and "Receita já recebida"**:
  it looks for "Dinheiro já entrou ou saiu", which is no longer in `src/`. Use the flow above.
- **Dashboard cards show "—" while loading.** Wait for a value before taking a screenshot.
- **`errors` is never empty.** A 404 for `/apps/theming/favicon/librefinance` and a `fallbackFocus`
  message already appear on `main`. Look for anything else.
- **Port 18836 is the default in `playwright.config.mjs`** and may belong to another lab. This one uses 18890.

## Troubleshooting

- **`composer install` rejects the PHP version**: the host PHP is older than 8.3. Keep
  `--ignore-platform-req=php` and run PHPUnit in the container, as above.
- **Playwright's own Chromium is missing**: the driver falls back to `/usr/bin/chromium`. For
  `npx playwright test`, set `LF_E2E_CHROMIUM_PATH`.
