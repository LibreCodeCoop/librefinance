<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Public demo kit

A disposable Nextcloud where anyone can try LibreFinance without an account, as planned in issue
#643. **No public demo exists yet.** It needs a named person for updates, abuse and monitoring first.

Never run it on a server that holds real data, and never enable the `librefinance_demo` app outside it:
the app creates accounts for anyone who asks.

## Try it on your computer

You need Docker with Compose, about 2 GB of free memory, and a built LibreFinance (a release package, or
this repository after `npm ci --include=dev && npm run build`).

    LF_APP_DIR=/path/to/librefinance ./reset.sh

Open <http://127.0.0.1:8080>. To remove everything:

    docker compose --project-name librefinance-demo down --volumes

`docker compose` asks for the variables that `reset.sh` creates. For other commands, give them any value.

## How it works

    visitor -> proxy -> Nextcloud with LibreFinance -> database in memory
                             X no way out

- **One account per visit.** The start page creates an account with a random name, adds three example
  workspaces and signs the visitor in. It ends after two hours. At most 50 exist at the same time, and
  each address can start 5 per hour.
- **No way out.** Nextcloud and the database are in a network without internet. Only the proxy is outside.
- **Only LibreFinance is reachable.** The proxy answers 404 for the sign-in form, settings, files,
  WebDAV and the Nextcloud APIs, and limits the requests of each address.
- **Everything is erased.** `reset.sh` destroys the containers, the files and the database, and creates
  them again with new passwords. Nothing is cleaned table by table.
- **It opens only if the checks pass.** `check.sh` proves that there is no way out, and that one visitor
  cannot open the workspaces of another. Until then, visitors see a maintenance page.

## Put it on a server

Use a machine with nothing else on it, and its own domain.

| Variable | Meaning | Default |
|---|---|---|
| `LF_APP_DIR` | folder of the built app | required |
| `DEMO_LISTEN` | address and port of the proxy | `127.0.0.1:8080` |
| `DEMO_HOST` | public name | `127.0.0.1 localhost` |
| `DEMO_PROTOCOL` | `https` behind a server that does HTTPS | `http` |
| `DEMO_SUBNET` | private network of the demo | `172.31.243.0/24` |

Run `reset.sh` every night with the scheduler of the system, and make a failure warn the responsible person.

**HTTPS is not included.** If another server does it in front of this proxy, every visitor arrives with the
address of that server and shares one limit. Before opening, add HTTPS to `haproxy.cfg`, or make it accept
the visitor's address only from that server.

## Before opening to the public

- [ ] Responsible person, substitute and monthly cost
- [ ] Security review of the start page, the only part that creates accounts
- [ ] HTTPS and the limits by address, tested from outside
- [ ] Monitoring of the page, disk, memory and last reset
- [ ] How long the proxy keeps access records (today: two files of 5 MB)
- [ ] Two weeks with a few invited people
