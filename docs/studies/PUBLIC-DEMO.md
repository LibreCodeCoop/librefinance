<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Plan: a public demo with synthetic data

Plan for issue #643, written on **30/12/2026**. **No server, account or address was created, and
nothing here was tested on the internet.** Nextcloud settings come from its
[configuration reference](https://docs.nextcloud.com/server/latest/admin_manual/configuration_server/config_sample_php_parameters.html).

## Decision to take first

**Who answers for the demo?** It needs a named person for updates, abuse and monitoring, and a
substitute. Without that person, do not open it: an abandoned public server is a risk to the project.

## How to keep visitors apart

The issue says visitors never see what others entered. That excludes one shared account.

| Option | Separation | Cost | Result |
|---|---|---|---|
| One shared account | none | low | refused |
| **One temporary account per visit, on one Nextcloud** | by the LibreFinance membership and Nextcloud permissions | low | **proposed** |
| One Nextcloud per visit | complete | high: memory and a delay at the start | later, if abuse requires it |

A small start page creates a random account, copies the three example workspaces to it and signs the
visitor in, without asking for name or e-mail. This page does not exist and must be written. It is the
only part with permission to create accounts, so it needs its own security review.

## Architecture

```text
internet -> proxy (HTTPS, limits) -> start page -> Nextcloud with LibreFinance -> database
                                                        X no way out to the internet
```

- A server or virtual machine used for nothing else, with no route to other systems of the maintainer.
- Its own domain, which is not a subdomain that shares cookies with other services.
- Nextcloud and the database can answer the proxy, and cannot open connections to the outside. The firewall enforces it, not the app.
- No real credential on the machine. Passwords of the database and the administrator are created at each reset.
- The administration screen is not reachable from the internet.

## What is blocked

| Connection | How |
|---|---|
| E-mail | `mail_smtpmode` set to `null`, and no way out |
| Bank and payments | no connector app installed, and no way out |
| Taxes | the NFS-e app is not installed |
| Artificial intelligence | no provider installed |
| Other apps | `appstoreenabled` set to `false`; only the apps the demo needs are active |
| Sharing, public links and federation | turned off, and user names are not suggested |
| Uploads | small quota per account and small maximum size, because a public upload can be abused |

**Check before opening:** a workspace owner can add another person by user name. Names must be random
and impossible to guess, or the demo must refuse new members.

## Reset

1. Every night, at a time shown on the page, close the start page.
2. Destroy the database, the files and the logs that contain what visitors typed.
3. Create everything again from a fixed image and the example data of #627.
4. Run a short check: sign in, open the three workspaces, prove that one visitor does not see another.
5. Open the start page only if the check passed. If not, show a maintenance page and warn the responsible person.

A temporary account also ends after two hours. The reset **recreates** the server and never cleans
tables one by one, so nothing can be left behind.

## Text for the visitor

> **Demonstração.** Os dados são fictícios e tudo é apagado todas as noites. Não digite dados reais,
> senhas ou documentos. Versão {versão}.

> **Demo.** The data is made up and everything is erased every night. Do not enter real data,
> passwords or documents. Version {version}.

The notice stays on every screen, not only on the first one. The version comes from the installed
app, never from a text written by hand.

## Example workspaces

| Workspace | Shows |
|---|---|
| Personal | accounts, categories, bills of the month |
| Small business | customers, invoices, bank statement to reconcile, overdue items |
| Cooperative | members, projects, result of the period |

Dates must move with the calendar, or the demo opens with every bill overdue. Reuse the generator of
#627 and do not create a second one. Tax IDs must be visibly fictitious, and names must not belong to
real companies.

## Limits and monitoring

Starting values, to adjust with real use.

| Limit | Value |
|---|---|
| New accounts per address | 5 per hour |
| Accounts at the same time | 50, then a page asks to try later |
| Space per account | 20 MB |
| Requests | limit of the proxy, with the Nextcloud limits left on |

Watch: page answers, disk, memory, number of accounts, result of the last reset, and age of the
installed versions. Keep access records for a short time, and say so on the page: an IP address is
personal data.

| Task | When |
|---|---|
| Security update of Nextcloud and the system | at most 7 days after the release; critical ones on the same day, or close the demo |
| Update of LibreFinance | at each release |
| Read alerts | every working day |
| Turn off | one documented command, tested before opening |

## Order of work

1. Name the responsible person and approve the monthly cost.
2. Finish the example data of #627, and publish a first version of the app.
3. Write the start page and the reset, and test them on a machine without public access.
4. Security review: isolation between visitors, way out to the internet, uploads, limits.
5. Open to a few invited people for two weeks, then to everyone.

## Acceptance tests

- [ ] From inside the server, a connection to any outside address fails.
- [ ] Two visitors at the same time do not see names, files, workspaces or searches of each other.
- [ ] After a reset, a text typed before it is in no table, file, log or backup.
- [ ] A failed reset keeps the demo closed and warns someone.
- [ ] The limit of accounts works, and the page explains it.
- [ ] The version shown is the installed one.
- [ ] The notice is read by a screen reader, and works at 320 px.
